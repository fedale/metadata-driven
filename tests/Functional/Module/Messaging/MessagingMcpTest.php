<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Messaging;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The messages through the MCP server (docs/mcp.md, "Messages"): only over a connection given them, and
 * the member's own conversations alone. Two members are called Bob Smith.
 */
final class MessagingMcpTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    /** @var array<string, string> name => user id */
    private array $ids = [];
    /** @var array<string, string> name => token */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $limits = $container->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(McpSwitch::class)->enable(true);
        foreach (['ada' => 'Ada', 'bob' => 'Bob', 'bob2' => 'Bob', 'carl' => 'Carl'] as $name => $first) {
            $this->ids[$name] = $container->get(UserManagerInterface::class)->createUser($name.'@example.com', self::PASSWORD, $first, 'Smith');
            $container->get(RbacManagerInterface::class)->assign($name.'@example.com', Permissions::API_TOKENS);
            $container->get(RbacManagerInterface::class)->assign($name.'@example.com', Permissions::MESSAGES);
            $this->tokens[$name] = $this->token($name, ApiKeyScope::Write, true);
        }
    }

    public function testSendsAndReads(): void
    {
        $recipients = $this->tool('ada', 'list_message_recipients');
        self::assertSame(['Bob Smith (bob2@example.com)', 'Bob Smith (bob@example.com)', 'Carl Smith'], self::sorted(array_column(self::rows($recipients['members']), 'name')));
        self::assertSame([], $recipients['groups']);

        $sent = $this->tool('ada', 'send_message', ['to' => ['carl smith'], 'text' => 'Hello **Carl**']);
        self::assertIsString($sent['conversation']);
        self::assertSame('/messages/'.$sent['conversation'], $sent['url']);
        $group = $this->tool('ada', 'send_message', ['to' => ['Carl Smith', $this->ids['bob']], 'group_name' => 'Sales', 'text' => 'Welcome'])['conversation'];
        self::assertSame($group, $this->tool('carl', 'send_message', ['conversation' => 'sales', 'text' => 'Thanks'])['conversation']);
        self::assertSame(['Sales'], array_column(self::rows($this->tool('bob', 'list_message_recipients')['groups']), 'name'));

        $list = $this->tool('carl', 'list_conversations', ['unread' => true]);
        self::assertSame(1, $list['unread']);
        self::assertSame(['Ada Smith'], array_column(self::rows($list['conversations']), 'title'));
        self::assertCount(2, self::rows($this->tool('carl', 'list_conversations')['conversations']));

        $read = $this->tool('bob', 'read_conversation', ['conversation' => 'Sales', 'limit' => 1]);
        self::assertSame([['Thanks'], 2], [array_column(self::rows($read['messages']), 'body'), $read['next']]);
        self::assertSame(['Welcome'], array_column(self::rows($this->tool('bob', 'read_conversation', ['conversation' => $group, 'before' => 2])['messages']), 'body'));
        // Read here, unread still.
        self::assertSame(2, $this->tool('bob', 'list_conversations')['unread']);
    }

    public function testNobodyElsesConversation(): void
    {
        $id = $this->tool('ada', 'send_message', ['to' => ['Carl Smith'], 'text' => 'A secret'])['conversation'];
        self::assertSame('No such conversation of yours.', $this->error('bob', 'read_conversation', ['conversation' => $id]));
        self::assertSame('No such conversation of yours.', $this->error('bob', 'send_message', ['conversation' => $id, 'text' => 'Hi']));
        self::assertSame([], $this->tool('bob', 'list_conversations')['conversations']);
    }

    public function testWhoItGoesToIsNamedWithoutDoubt(): void
    {
        self::assertStringContainsString('"Bob Smith" is no member', $this->error('ada', 'send_message', ['to' => ['Bob Smith'], 'text' => 'Hi']));
        self::assertStringContainsString('"Nobody" is no member', $this->error('ada', 'send_message', ['to' => ['Nobody'], 'text' => 'Hi']));
        self::assertStringContainsString('"Sales" is no group of yours', $this->error('ada', 'send_message', ['conversation' => 'Sales', 'text' => 'Hi']));
        self::assertStringContainsString('Give either', $this->error('ada', 'send_message', ['text' => 'Hi']));
        self::assertStringContainsString('Give either', $this->error('ada', 'send_message', ['to' => ['Carl Smith'], 'conversation' => 'Sales', 'text' => 'Hi']));
        self::assertSame('A conversation of several members needs a name.', $this->error('ada', 'send_message', ['to' => ['Carl Smith', $this->ids['bob']], 'text' => 'Hi']));
        foreach (['Sales', 'Sales'] as $name) {
            $this->tool('ada', 'send_message', ['to' => ['Carl Smith'], 'group_name' => $name, 'text' => 'Hi']);
        }
        self::assertStringContainsString('"Sales" is the name of several', $this->error('ada', 'send_message', ['conversation' => 'Sales', 'text' => 'Hi']));
    }

    public function testOnlyAConnectionGivenTheMessages(): void
    {
        $this->tokens['old'] = $this->token('ada', ApiKeyScope::Write, false);
        $this->tokens['key'] = self::getContainer()->get(ApiKeyManager::class)->create('Sync', Permissions::SUPER_ADMIN_ROLE, null, null)->token;
        foreach (['old', 'key'] as $as) {
            foreach ([['list_message_recipients', []], ['list_conversations', []], ['read_conversation', ['conversation' => 'Sales']], ['send_message', ['to' => ['Carl Smith'], 'text' => 'Hi']]] as [$tool, $arguments]) {
                self::assertStringContainsString('was not given the messages', $this->error($as, $tool, $arguments));
            }
        }
        $this->tokens['reader'] = $this->token('ada', ApiKeyScope::Read, true);
        $this->tool('reader', 'list_conversations');
        $this->tool('reader', 'list_message_recipients');
        self::assertStringContainsString('may only read the messages', $this->error('reader', 'send_message', ['to' => ['Carl Smith'], 'text' => 'Hi']));

        self::getContainer()->get(RbacManagerInterface::class)->revoke('ada@example.com', Permissions::MESSAGES);
        self::assertStringContainsString('messages.use', $this->error('ada', 'list_conversations'));
        self::assertStringContainsString('messages.use', $this->error('ada', 'send_message', ['to' => ['Carl Smith'], 'text' => 'Hi']));
    }

    private function token(string $name, ApiKeyScope $scope, bool $messages): string
    {
        return self::getContainer()->get(ApiKeyManager::class)->createPersonal('Chats', $name.'@example.com', $scope, 30, $messages)->token;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function tool(string $as, string $name, array $arguments = []): array
    {
        $result = $this->ask($as, $name, $arguments);
        self::assertFalse($result['isError'], json_encode($result, \JSON_THROW_ON_ERROR));

        return self::map($result['structuredContent']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function error(string $as, string $name, array $arguments = []): string
    {
        $result = $this->ask($as, $name, $arguments);
        self::assertTrue($result['isError'], json_encode($result, \JSON_THROW_ON_ERROR));
        $text = self::rows($result['content'])[0]['text'];
        self::assertIsString($text);

        return $text;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function ask(string $as, string $name, array $arguments): array
    {
        $this->client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$as], 'CONTENT_TYPE' => 'application/json'], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]], \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        self::assertResponseIsSuccessful($content);

        return self::map(self::map(json_decode($content, true))['result'] ?? null);
    }

    /**
     * @param array<mixed> $names
     *
     * @return list<mixed>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(self::map(...), $value));
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);
        $map = [];
        foreach ($value as $key => $member) {
            $map[(string) $key] = $member;
        }

        return $map;
    }
}
