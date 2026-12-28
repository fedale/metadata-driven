<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application;

use App\Module\Messaging\Contract\Dto\WorkflowMessage;
use App\Module\Messaging\Contract\Exception\WorkflowMessageRefused;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Contract\WorkflowMessagesInterface;
use App\Module\Messaging\Domain\Exception\ConversationNotFound;
use App\Module\Messaging\Domain\Exception\MessagingRefused;
use App\Module\Messaging\Domain\Model\Person;
use App\Module\User\Contract\ActingUserInterface;
use App\Module\User\Contract\Exception\NotAMember;
use App\Shared\Message\Message;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Written through Conversations as the member, who is signed in for the time it takes: nothing is
 * let through that they could not write on the page.
 */
#[AsAlias(WorkflowMessagesInterface::class)]
final readonly class WorkflowMessages implements WorkflowMessagesInterface
{
    public function __construct(
        private Conversations $conversations,
        private MessagingAccess $access,
        private ActingUserInterface $acting,
        private LoggerInterface $logger,
    ) {
    }

    public function groups(): array
    {
        if (!$this->access->available()) {
            return [];
        }
        $groups = $this->conversations->groups();
        asort($groups, \SORT_NATURAL | \SORT_FLAG_CASE);

        return $groups;
    }

    public function asText(string $value): string
    {
        // What opens an emphasis, a code, a link, an image, HTML or a table cell; "@[" is a token.
        // Not every sign: the excerpts and the API give the text as it is written.
        return (string) preg_replace('/[\\\\`*\[\]<|~]|(?<![\pL\pN])_|_(?![\pL\pN])/u', '\\\\$0', mb_scrub($value));
    }

    public function recordToken(string $objectId, string $recordId): string
    {
        return \sprintf('@[%s:%s:%s]', ReferenceKind::Record->value, strtolower($objectId), strtolower($recordId));
    }

    public function reached(WorkflowMessage $message): array
    {
        return $this->as($message->from, function () use ($message): array {
            if (null !== $message->group) {
                $conversation = $this->conversations->get($message->group);
                if (!$conversation->isGroup()) {
                    throw new ConversationNotFound();
                }
                $people = $this->conversations->people($conversation);
                $this->conversations->check($message->text, $people);
                $readers = $this->conversations->readers($people);
                if ([] === $readers) {
                    throw Conversations::noReaders();
                }

                return array_map(static fn (Person $person): string => $person->email, $readers);
            }
            $to = $this->recipients($message);
            foreach ([] === $to ? [null] : array_keys($to) as $userId) {
                $this->conversations->check($message->text, null === $userId ? [] : [$this->access->me(), $userId]);
            }

            return array_values($to);
        });
    }

    public function send(WorkflowMessage $message): void
    {
        try {
            $this->as($message->from, function () use ($message): void {
                if (null !== $message->group) {
                    $this->conversations->send($message->group, $message->text, null, $message->workflow);

                    return;
                }
                foreach (array_keys($this->recipients($message)) as $userId) {
                    try {
                        $this->conversations->start([$userId], null, $message->text, $message->workflow);
                    } catch (\Throwable $e) {
                        // The others get theirs.
                        $this->failed($message, $e);
                    }
                }
            });
        } catch (\Throwable $e) {
            // The run's writes are kept already: they can't be undone for this.
            $this->failed($message, $e);
        }
    }

    /**
     * @return array<string, string> user id => email, of those the member may write to
     */
    private function recipients(WorkflowMessage $message): array
    {
        $wanted = array_map(mb_strtolower(...), $message->to);
        $to = [];
        foreach ($this->access->others() as $userId => $member) {
            if (\in_array(mb_strtolower($member->email), $wanted, true)) {
                $to[$userId] = $member->email;
            }
        }

        return $to;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     *
     * @throws WorkflowMessageRefused
     */
    private function as(string $member, callable $work): mixed
    {
        try {
            return $this->acting->actAs($member, function () use ($member, $work): mixed {
                if (!$this->access->available()) {
                    throw new WorkflowMessageRefused(new Message('messaging.workflow_sender', '%user%, who activated the workflow, may not use the messages.', ['user' => $member]));
                }

                try {
                    return $work();
                } catch (ConversationNotFound $e) {
                    throw new WorkflowMessageRefused(new Message('messaging.workflow_group', '%user%, who activated the workflow, is not in the group it writes to.', ['user' => $member]), $e);
                } catch (MessagingRefused $e) {
                    throw new WorkflowMessageRefused($e->reason, $e);
                }
            });
        } catch (NotAMember $e) {
            throw new WorkflowMessageRefused(new Message('messaging.workflow_sender', '%user%, who activated the workflow, may not use the messages.', ['user' => $member]), $e);
        }
    }

    private function failed(WorkflowMessage $message, \Throwable $e): void
    {
        $this->logger->error('A message of the workflow "{workflow}" could not be sent: {reason}', ['workflow' => $message->workflow, 'reason' => $e->getMessage(), 'exception' => $e]);
    }
}
