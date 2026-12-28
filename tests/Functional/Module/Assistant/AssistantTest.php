<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Assistant;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Assistant\Application\AssistantSwitch;
use App\Module\Assistant\Application\AssistantTools;
use App\Module\Assistant\Domain\UsageStore;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\User\Application\Deletion\AccountDeletion;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\ScriptedModel;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The assistant in the application (phase 4 of docs/internal/mcp-plan.md, docs/assistant.md),
 * talking to a scripted model: off until an admin turns it on, for the members holding
 * assistant.use; a tool that reads runs alone, one that writes waits for the member's yes; the
 * history names the assistant; the month's tokens counted against the plan; each member's
 * conversations theirs, gone with their account.
 *
 * The member, ada, holds the user role: reading and creating projects, and assistant.use.
 */
final class AssistantTest extends WebTestCase
{
    use SignsIn;

    private const string MEMBER = 'ada@example.com';

    private KernelBrowser $client;

    private ScriptedModel $model;

    private string $token = '';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One kernel for the whole test: the scripted model keeps its replies between requests.
        $this->client->disableReboot();
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('project', 'Project', 'Projects');
        $metadata->createField('project', 'name', 'text', 'Name', required: true);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_USER_ASSISTED', 'Assisted', [
            Permissions::record('project', RecordAction::Read),
            Permissions::record('project', RecordAction::Create),
            Permissions::ASSISTANT,
        ]);
        $this->model = $container->get(ScriptedModel::class);
        $container->get(AssistantSwitch::class)->enable(true);
        self::signIn($this->client, self::MEMBER, ['ROLE_USER_ASSISTED']);
    }

    public function testOffUntilAnAdminTurnsItOn(): void
    {
        self::getContainer()->get(AssistantSwitch::class)->enable(false);
        $this->client->request('GET', '/assistant/conversations');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('#assistant-panel');

        // The settings page turns it on: then the button and the panel are on every page.
        self::signIn($this->client, 'admin@example.com', [Permissions::SETTINGS]);
        $crawler = $this->client->request('GET', '/admin/settings/assistant');
        self::assertSelectorTextContains('#assistant-switch', 'The assistant is off');
        $this->client->submit($crawler->selectButton('Turn on')->form());
        self::assertTrue(self::getContainer()->get(AssistantSwitch::class)->enabled());

        // Not for a member without assistant.use, though.
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('#assistant-panel');
        $this->client->request('GET', '/assistant/conversations');
        self::assertResponseStatusCodeSame(403);

        $this->signInAgain(self::MEMBER);
        $this->client->request('GET', '/');
        self::assertSelectorExists('#assistant-panel');
        self::assertSelectorExists('.md-assistant-toggle');

        // Without a model (ASSISTANT_DSN), it cannot be turned on.
        $this->model->configured = false;
        self::getContainer()->get(AssistantSwitch::class)->enable(false);
        $this->signInAgain('admin@example.com');
        $this->client->request('GET', '/admin/settings/assistant');
        self::assertSelectorTextContains('#assistant-switch', 'no ASSISTANT_DSN');
    }

    public function testAReadingToolRunsAlone(): void
    {
        $this->model->calls([['list_objects', new \stdClass()]], 'Let me look.')->says('You have **projects**.', 300);

        $events = $this->post('/assistant/conversations', ['text' => 'What can I see?']);
        self::assertSame(['conversation', 'text', 'reply', 'tool', 'tool', 'text', 'reply', 'done'], array_column($events, 0));
        self::assertSame(['running', 'done'], [$events[3][1]['status'], $events[4][1]['status']]);
        self::assertSame('List objects', $events[3][1]['title']);
        self::assertSame('<p>You have <strong>projects</strong>.</p>', trim((string) self::scalar($events[6][1]['html'])));
        $id = (string) self::scalar($events[0][1]['id']);
        self::assertSame('What can I see?', $events[0][1]['title']);

        // The tool's result went back to the model, with the thinking block as it came.
        $second = $this->model->requests[1]['messages'];
        self::assertCount(3, $second);
        self::assertSame(['type' => 'provider', 'provider' => 'scripted', 'data' => ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']], self::map(self::list($second[1]['content'])[0]));
        $result = self::map(self::list($second[2]['content'])[0]);
        self::assertSame('tool_result', $result['type']);
        self::assertFalse($result['is_error']);
        self::assertStringContainsString('"project"', (string) self::scalar($result['content']));
        // The system prompt names the workspace and the language.
        self::assertStringContainsString('answer in English', $this->model->requests[0]['system']);
        self::assertContains('create_record', array_column($this->model->requests[0]['tools'], 'name'));

        // Kept: listed, and shown again.
        self::assertSame([$id], array_column(self::list($this->json('GET', '/assistant/conversations')['conversations']), 'id'));
        $conversation = $this->json('GET', '/assistant/conversations/'.$id);
        self::assertSame(['user', 'assistant', 'tool', 'assistant'], array_column(self::list($conversation['items']), 'kind'));
        self::assertSame('done', self::list($conversation['items'])[2]['status']);
        self::assertSame([], $conversation['pending']);

        // Its tokens counted for the month.
        self::assertSame(400, self::getContainer()->get(UsageStore::class)->thisMonth());
    }

    public function testAWriteWaitsForTheMembersYes(): void
    {
        $this->model->calls([['create_record', ['object' => 'project', 'values' => ['name' => 'Apollo']]]], 'I will create it.');
        $events = $this->post('/assistant/conversations', ['text' => 'Create the project Apollo']);
        self::assertSame(['conversation', 'text', 'reply', 'confirm', 'done'], array_column($events, 0));
        $call = self::list($events[3][1]['calls'])[0];
        self::assertSame(['create_record', 'Create a record', false], [$call['name'], $call['title'], $call['destructive']]);
        self::assertStringContainsString('"Apollo"', (string) self::scalar($call['arguments']));
        self::assertTrue($events[4][1]['waiting']);
        self::assertSame([], $this->projects());
        $id = (string) self::scalar($events[0][1]['id']);
        self::assertCount(1, self::list($this->json('GET', '/assistant/conversations/'.$id)['pending']));

        $this->model->says('Created.');
        $events = $this->post('/assistant/conversations/'.$id.'/decision', ['allowed' => true]);
        self::assertSame(['tool', 'tool', 'text', 'reply', 'done'], array_column($events, 0));
        self::assertSame('done', $events[1][1]['status']);
        self::assertSame(['Apollo'], $this->projects());

        // The history names the assistant, the member the actor.
        $activity = self::getContainer()->get(Connection::class)->fetchAssociative("SELECT actor, path, path_ref, path_label FROM core.record_activity WHERE object_name = 'project'");
        self::assertSame(['actor' => self::MEMBER, 'path' => 'assistant', 'path_ref' => $id, 'path_label' => 'scripted-1'], $activity);

        // Nothing waits any more.
        $this->client->request('POST', '/assistant/conversations/'.$id.'/decision', server: $this->headers(), content: '{"allowed": true}');
        self::assertResponseStatusCodeSame(409);
    }

    /** It writes to other members once allowed, who it goes to shown by name; it reads none of their messages. */
    public function testItSendsMessagesAndReadsNone(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->assign(self::MEMBER, Permissions::MESSAGES);
        self::getContainer()->get(UserManagerInterface::class)->createUser('bob@example.com', self::PASSWORD, 'Bob', 'Smith');
        $rbac->assign('bob@example.com', Permissions::MESSAGES);

        $this->model->calls([['list_message_recipients', new \stdClass()]])->calls([['send_message', ['to' => ['Bob Smith'], 'text' => 'Apollo starts today']]]);
        $events = $this->post('/assistant/conversations', ['text' => 'Tell Bob that Apollo starts today']);
        $id = (string) self::scalar($events[0][1]['id']);
        $tools = array_column($this->model->requests[0]['tools'], 'name');
        self::assertContains('send_message', $tools);
        self::assertNotContains('list_conversations', $tools);
        self::assertNotContains('read_conversation', $tools);
        $confirm = array_values(array_filter($events, static fn (array $event): bool => 'confirm' === $event[0]))[0][1];
        self::assertStringContainsString('"Bob Smith"', (string) self::scalar(self::list($confirm['calls'])[0]['arguments']));
        $messages = static fn (): mixed => self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT body FROM core.message');
        self::assertSame([], $messages());

        // Asked for by name all the same, there is no such tool.
        $this->model->calls([['list_conversations', new \stdClass()]])->says('Sent.');
        $this->post('/assistant/conversations/'.$id.'/decision', ['allowed' => true]);
        self::assertSame(['Apollo starts today'], $messages());
        self::assertStringNotContainsString('lastMessage', json_encode($this->lastMessages(), \JSON_THROW_ON_ERROR));
    }

    public function testADeclinedCallDoesNotRun(): void
    {
        $this->model->calls([['create_record', ['object' => 'project', 'values' => ['name' => 'Apollo']]]]);
        $events = $this->post('/assistant/conversations', ['text' => 'Create the project Apollo']);
        $id = (string) self::scalar($events[0][1]['id']);

        $this->model->says('As you wish.');
        $events = $this->post('/assistant/conversations/'.$id.'/decision', ['allowed' => false]);
        self::assertSame('declined', $events[0][1]['status']);
        self::assertSame([], $this->projects());
        $result = self::map(self::list(self::map($this->lastMessages()[2])['content'])[0]);
        self::assertSame([AssistantTools::DECLINED, true], [$result['content'], $result['is_error']]);
        self::assertSame('declined', self::list($this->json('GET', '/assistant/conversations/'.$id)['items'])[1]['status']);

        // Writing on while a call waits declines it too.
        $this->model->calls([['create_record', ['object' => 'project', 'values' => ['name' => 'Gemini']]]])->says('Fine.');
        $this->post('/assistant/conversations/'.$id.'/messages', ['text' => 'Create Gemini']);
        $this->post('/assistant/conversations/'.$id.'/messages', ['text' => 'No, never mind.']);
        $messages = $this->lastMessages();
        self::assertSame(AssistantTools::DECLINED, self::map(self::list(self::map($messages[\count($messages) - 2])['content'])[0])['content']);
        self::assertSame('No, never mind.', self::map($messages[\count($messages) - 1])['content']);
        self::assertSame([], $this->projects());
    }

    public function testTheToolsActAsTheMember(): void
    {
        // Ada may not delete projects: the tool refuses, and the model reads why.
        $this->model->calls([['delete_record', ['object' => 'project', 'id' => '0193a0c4-0000-7000-8000-000000000001']]])->says('You may not.');
        $events = $this->post('/assistant/conversations', ['text' => 'Delete it']);
        $id = (string) self::scalar($events[0][1]['id']);
        $events = $this->post('/assistant/conversations/'.$id.'/decision', ['allowed' => true]);
        self::assertSame('error', $events[1][1]['status']);
        $result = self::map(self::list(self::map($this->lastMessages()[2])['content'])[0]);
        self::assertTrue($result['is_error']);
        self::assertStringContainsString('may not', (string) self::scalar($result['content']));

        // Nor change the model: admin.metadata is not hers.
        $this->model->calls([['create_object', ['name' => 'task', 'label' => 'Task', 'plural' => 'Tasks']]])->says('No.');
        $this->post('/assistant/conversations/'.$id.'/messages', ['text' => 'Add tasks']);
        $events = $this->post('/assistant/conversations/'.$id.'/decision', ['allowed' => true]);
        self::assertSame('error', $events[1][1]['status']);
    }

    public function testTheMonthsBudget(): void
    {
        $workspace = self::getContainer()->get(CurrentWorkspace::class)->id();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE core.workspace SET plan = 'starter' WHERE id = ?", [$workspace]);
        self::getContainer()->get(UsageStore::class)->count(2_000_000);

        $events = $this->post('/assistant/conversations', ['text' => 'Hello']);
        self::assertSame(['conversation', 'notice', 'done'], array_column($events, 0));
        self::assertStringContainsString('every token this workspace\'s plan gives it this month', (string) self::scalar($events[1][1]['message']));
        self::assertSame([], $this->model->requests);

        self::signIn($this->client, 'admin@example.com', [Permissions::SETTINGS]);
        $this->client->request('GET', '/admin/settings/assistant');
        self::assertSelectorTextContains('#assistant-usage', '2 000 000 of 2 000 000');
    }

    public function testFailuresAreTold(): void
    {
        $this->model->fails('The Claude API is busy: try again in a moment.')->refuses();
        $events = $this->post('/assistant/conversations', ['text' => 'Hello']);
        self::assertSame(['conversation', 'notice', 'done'], array_column($events, 0));
        self::assertSame('The Claude API is busy: try again in a moment.', $events[1][1]['message']);

        $id = (string) self::scalar($events[0][1]['id']);
        $events = $this->post('/assistant/conversations/'.$id.'/messages', ['text' => 'Hello again']);
        self::assertSame('The assistant declined to answer this.', $events[0][1]['message']);
        // Neither left a reply in the conversation.
        self::assertSame(['user', 'user'], array_column(self::list($this->json('GET', '/assistant/conversations/'.$id)['items']), 'kind'));
    }

    public function testEachMembersOwnConversations(): void
    {
        $this->model->says('Hi.');
        $id = (string) self::scalar($this->post('/assistant/conversations', ['text' => 'Hello'])[0][1]['id']);

        // A request without the panel's token changes nothing.
        $this->client->request('POST', '/assistant/conversations/'.$id.'/messages', server: ['CONTENT_TYPE' => 'application/json'], content: '{"text": "x"}');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/assistant/conversations', server: $this->headers(), content: '{"text": ""}');
        self::assertResponseStatusCodeSame(422);

        // Another member sees none of Ada's.
        self::signIn($this->client, 'grace@example.com', ['ROLE_USER_ASSISTED']);
        $this->token = '';
        self::assertSame([], $this->json('GET', '/assistant/conversations')['conversations']);
        $this->client->request('GET', '/assistant/conversations/'.$id);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('DELETE', '/assistant/conversations/'.$id, server: $this->headers());
        self::assertResponseStatusCodeSame(404);

        // Ada deletes it; her account takes the others with it.
        $this->signInAgain(self::MEMBER);
        $this->client->request('DELETE', '/assistant/conversations/'.$id, server: $this->headers());
        self::assertResponseStatusCodeSame(204);
        $this->model->says('Hi.');
        $this->post('/assistant/conversations', ['text' => 'Hello']);
        self::assertCount(1, self::list($this->json('GET', '/assistant/conversations')['conversations']));
        self::getContainer()->get(AccountDeletion::class)->deleteByAdmin(self::MEMBER);
        self::assertSame(0, (int) self::scalar(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM core.assistant_conversation')));
    }

    /**
     * @return list<array<string, mixed>> the messages of the last request to the model
     */
    private function lastMessages(): array
    {
        $last = array_last($this->model->requests);
        self::assertNotNull($last);

        return $last['messages'];
    }

    /**
     * Signs in again someone signed in before in the test, and forgets the token of the last page.
     */
    private function signInAgain(string $email): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email));
        $this->token = '';
    }

    /**
     * Posts to the panel's endpoint: the server-sent events of the answer, [type, data] each.
     *
     * @param array<string, mixed> $body
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private function post(string $url, array $body): array
    {
        $this->client->request('POST', $url, server: $this->headers(), content: json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/event-stream', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $events = [];
        foreach (preg_split('/\n\n/', trim((string) $this->client->getInternalResponse()->getContent())) ?: [] as $raw) {
            $type = 'message';
            $data = '';
            foreach (explode("\n", $raw) as $line) {
                if (str_starts_with($line, 'event:')) {
                    $type = trim(substr($line, 6));
                } elseif (str_starts_with($line, 'data:')) {
                    $data .= ltrim(substr($line, 5));
                }
            }
            if ('' !== $data) {
                $events[] = [$type, self::map(json_decode($data, true, 512, \JSON_THROW_ON_ERROR))];
            }
        }

        return $events;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $method, string $url): array
    {
        $this->client->request($method, $url);
        self::assertResponseIsSuccessful();

        return self::map(json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * The panel's token, read from a page, and the JSON headers.
     *
     * @return array<string, string>
     */
    private function headers(): array
    {
        if ('' === $this->token) {
            $crawler = $this->client->request('GET', '/');
            $this->token = (string) $crawler->filter('#assistant-panel')->attr('data-assistant-token-value');
        }

        return ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token];
    }

    /**
     * @return list<string> the projects' names
     */
    private function projects(): array
    {
        $names = [];
        foreach (self::getContainer()->get(RecordFinderInterface::class)->search('project', [])->records as $record) {
            $names[] = (string) self::scalar($record->values['name'] ?? null);
        }

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);
        $members = [];
        foreach ($value as $name => $item) {
            $members[(string) $name] = $item;
        }

        return $members;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(self::map(...), $value));
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        self::assertTrue(null === $value || \is_scalar($value));

        return $value;
    }
}
