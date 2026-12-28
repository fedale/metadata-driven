<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

use App\Module\Assistant\Domain\Block;
use App\Module\Assistant\Domain\Conversation;
use App\Module\Assistant\Domain\ConversationStore;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Intl\Languages;

/**
 * The assistant's loop (docs/assistant.md): the member's message to the model, the tools it calls
 * run in the process, their results back to it, until it answers. A tool that only reads runs at
 * once; a reply calling any other waits, all its calls with it, for the member's yes or no
 * (decide()). The conversation is only ever added to, saved after each step: a provider's own
 * blocks (Claude's thinking) go back to it as they came.
 */
final readonly class AssistantLoop
{
    public function __construct(
        private ChatModel $model,
        private AssistantTools $tools,
        private AssistantBudget $budget,
        private ConversationStore $conversations,
        private Workspaces $workspaces,
        private CurrentWorkspace $workspace,
        #[Autowire('%app.assistant.max_steps%')]
        private int $maxSteps,
    ) {
    }

    /**
     * The member's message, then the model's turn.
     */
    public function say(Conversation $conversation, string $text, string $locale, AssistantEvents $events): void
    {
        // Calls left waiting are declined by writing on; calls a failure left unanswered are
        // answered so: the model is owed a result for each.
        if (null !== $conversation->pending) {
            $this->answer($conversation, array_map(AssistantTools::declined(...), $conversation->pending));
        } else {
            $this->repair($conversation);
        }
        $conversation->add('user', $text);
        $this->conversations->save($conversation);
        $this->turn($conversation, $locale, $events);
    }

    /**
     * The member's yes or no to the calls waiting, then the model's turn on.
     */
    public function decide(Conversation $conversation, bool $allowed, string $locale, AssistantEvents $events): void
    {
        $calls = $conversation->pending;
        if (null === $calls) {
            return;
        }
        $results = [];
        foreach ($calls as $call) {
            $results[] = $allowed || $this->tools->runsAlone(self::name($call)) ? $this->run($conversation, $call, $events) : $this->decline($call, $events);
        }
        $this->answer($conversation, $results);
        $this->turn($conversation, $locale, $events);
    }

    private function turn(Conversation $conversation, string $locale, AssistantEvents $events): void
    {
        for ($step = 0; $step < $this->maxSteps; ++$step) {
            if ($this->budget->exhausted()) {
                $events->notice('The assistant used every token this workspace\'s plan gives it this month: it answers again next month.');

                return;
            }
            try {
                $reply = $this->model->reply($this->system($locale), $this->tools->definitions(), $conversation->messages, $events->text(...));
            } catch (ModelFailed $e) {
                $events->notice($e->getMessage());

                return;
            }
            $this->budget->count($reply->tokens);
            if (ModelReply::REFUSAL === $reply->stopReason) {
                // Declined by the model's safeguards: nothing of it is kept.
                $events->notice('The assistant declined to answer this.');

                return;
            }
            $conversation->add('assistant', $reply->content);
            $this->conversations->save($conversation);
            $text = self::text($reply->content);
            if ('' !== $text) {
                $events->reply($text);
            }
            $calls = $reply->toolCalls();
            if ([] === $calls) {
                return;
            }
            if (ModelReply::TOOL_CALLS !== $reply->stopReason) {
                // Cut off (max_tokens) in the middle of a call: answered so, not run.
                $this->answer($conversation, array_map(static fn (array $call): array => AssistantTools::result(\is_string($call['id'] ?? null) ? $call['id'] : '', 'The reply was cut off: this call did not run.', true), $calls));
                $events->notice('The reply was too long and was cut off.');

                return;
            }
            $waiting = array_values(array_filter($calls, fn (array $call): bool => !$this->tools->runsAlone(self::name($call))));
            if ([] !== $waiting) {
                $conversation->pending = $calls;
                $this->conversations->save($conversation);
                $events->confirm(array_map(fn (array $call): array => [
                    'id' => \is_string($call['id'] ?? null) ? $call['id'] : '',
                    'name' => self::name($call),
                    'title' => $this->tools->title(self::name($call)),
                    'arguments' => $call['input'] ?? null,
                    'destructive' => true === $this->tools->find(self::name($call))?->destructive(),
                ], $waiting));

                return;
            }
            $this->answer($conversation, array_map(fn (array $call): array => $this->run($conversation, $call, $events), $calls));
        }
        $events->notice('The assistant took too many steps for one message: tell it how to go on.');
    }

    /**
     * @param array<string, mixed> $call
     *
     * @return array{type: 'tool_result', call_id: string, content: string, is_error: bool}
     */
    private function run(Conversation $conversation, array $call, AssistantEvents $events): array
    {
        $id = \is_string($call['id'] ?? null) ? $call['id'] : '';
        $name = self::name($call);
        $events->tool($id, $name, $this->tools->title($name), 'running');
        $result = $this->tools->run($call, $conversation->id);
        $events->tool($id, $name, $this->tools->title($name), $result['is_error'] ? 'error' : 'done');

        return $result;
    }

    /**
     * @param array<string, mixed> $call
     *
     * @return array{type: 'tool_result', call_id: string, content: string, is_error: bool}
     */
    private function decline(array $call, AssistantEvents $events): array
    {
        $name = self::name($call);
        $events->tool(\is_string($call['id'] ?? null) ? $call['id'] : '', $name, $this->tools->title($name), 'declined');

        return AssistantTools::declined($call);
    }

    /**
     * The results of the last reply's calls, as the member's message; nothing waits any more.
     *
     * @param list<array<string, mixed>> $results
     */
    private function answer(Conversation $conversation, array $results): void
    {
        $conversation->pending = null;
        if ([] !== $results) {
            $conversation->add('user', $results);
        }
        $this->conversations->save($conversation);
    }

    /**
     * A reply whose calls a failure left unanswered (the request ended in the middle): each
     * answered as not run.
     */
    private function repair(Conversation $conversation): void
    {
        $calls = $conversation->unansweredCalls();
        if ([] !== $calls) {
            $conversation->add('user', array_map(static fn (array $call): array => AssistantTools::result(\is_string($call['id'] ?? null) ? $call['id'] : '', 'Interrupted: this call did not run.', true), $calls));
        }
    }

    private function system(string $locale): string
    {
        $workspace = $this->workspaces->byId($this->workspace->id())->name ?? 'metadata-driven';
        $language = Languages::exists($locale) ? Languages::getName($locale, 'en') : 'English';

        return <<<TEXT
            You are the assistant of "{$workspace}", a workspace of metadata-driven: a platform whose data model (objects, their fields, relations and statuses) is defined by its users. You work inside the application, for the member signed in, and answer in {$language} unless they write in another language. Today is {$this->today()}.

            Your tools act as that member, with their rights: an object or a field they may not read is not there, a write they may not make is refused. Start with list_objects, then describe_object for the fields of an object, before search_records, get_record and record_history; for a count, a sum or a figure by group, aggregate_records; for the figures the workspace follows, list_dashboards and read_dashboard.

            Any tool that writes (records, workflows, drafts, the model) runs only once the member allows it in the page, which shows them each call: call it when the member asked for the change, without asking them in words first, and say in one line what you are about to do. When they decline, ask what they want instead.

            To build or extend the application itself (objects, fields, statuses, roles), read describe_platform first: write the model as a draft package (write_draft, validate_draft, preview_draft), sum it up for the member, and install it with install_draft once they agree; its next version starts from export_draft, and goes through preview_upgrade and upgrade_draft, with the member's choice for each conflict. A small change to the model in place has its own tool (create_object, add_field, update_field, save_view, save_dashboard, save_block, change_navigation, save_role and the others).

            To write to other members, list_message_recipients then send_message: the message goes in the member's name. You can't read their conversations: say so when asked.

            Be brief. Write in Markdown; give a record's values, not its ids, unless asked. Links work to the workspace's own pages only, as paths: a record's /o/<object>/<id>/edit, an object's list /o/<object>, a dashboard /d/<name>; a link anywhere else, or an image, is shown as plain text.
            TEXT;
    }

    private function today(): string
    {
        return new \DateTimeImmutable()->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $call
     */
    private static function name(array $call): string
    {
        return \is_string($call['name'] ?? null) ? $call['name'] : '';
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    private static function text(array $content): string
    {
        $texts = [];
        foreach ($content as $block) {
            if (Block::TEXT === ($block['type'] ?? null) && \is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            }
        }

        return trim(implode("\n\n", $texts));
    }
}
