<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Messaging;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The messages over the REST API (phase 4 of docs/internal/messaging-plan.md): ada, bob and carl hold
 * messages.use, the admin is a super admin, each with a token that opens their messages.
 */
final class MessagingApiTest extends WebTestCase
{
    use SignsIn;

    private const string UNKNOWN = '0193f1d6-0000-7000-8000-000000000000';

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
        $container->get(MetadataManagerInterface::class)->createObject('deal', 'Deal', 'Deals');
        $container->get(MetadataManagerInterface::class)->createField('deal', 'name', 'text', 'Name');
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_SALES', null, [Permissions::record('deal', RecordAction::Read)]);
        foreach (['Ada' => [Permissions::MESSAGES, 'ROLE_SALES'], 'Bob' => [Permissions::MESSAGES], 'Carl' => [Permissions::MESSAGES], 'Root' => [Permissions::SUPER_ADMIN_ROLE]] as $name => $items) {
            $email = strtolower($name).'@example.com';
            $this->ids[$name] = $container->get(UserManagerInterface::class)->createUser($email, self::PASSWORD, $name, 'Smith');
            foreach ([Permissions::API_TOKENS, ...$items] as $item) {
                $container->get(RbacManagerInterface::class)->assign($email, $item);
            }
            $this->tokens[$name] = $this->token($name, ApiKeyScope::Write, true);
        }
    }

    public function testAConversation(): void
    {
        $members = $this->call('Ada', 'GET', '/conversations/members');
        self::assertSame(['Bob Smith', 'Carl Smith', 'Root Smith'], array_column(self::rows($members['data']), 'name'));

        $created = $this->call('Ada', 'POST', '/conversations', ['to' => [$this->ids['Bob']], 'body' => 'Hello **Bob**'], 201);
        $id = self::string($created['id']);
        self::assertSame('http://localhost/api/v1/conversations/'.$id, $this->client->getResponse()->headers->get('Location'));
        self::assertSame(['direct', 'Bob Smith', null], [$created['kind'], $created['title'], $created['manager']]);
        // The one they have, written to again.
        self::assertSame($id, $this->call('Ada', 'POST', '/conversations', ['to' => [$this->ids['Bob']], 'body' => 'Are you there?'], 201)['id']);

        $list = $this->call('Bob', 'GET', '/conversations');
        self::assertSame(['unread' => 2], $list['meta']);
        $listed = self::rows($list['data'])[0];
        self::assertSame([$id, 'Ada Smith', 2], [$listed['id'], $listed['title'], $listed['unread']]);
        self::assertIsArray($listed['lastMessage']);
        self::assertSame('Are you there?', $listed['lastMessage']['body']);

        // Reading them here marks nothing read; saying so does, never back nor beyond the last.
        $first = self::rows($this->call('Bob', 'GET', "/conversations/$id/messages")['data'])[0];
        self::assertSame(['Hello **Bob**', false, ['id' => $this->ids['Ada'], 'name' => 'Ada Smith']], [$first['body'], $first['mine'], $first['author']]);
        self::assertSame(2, $this->call('Bob', 'GET', "/conversations/$id")['unread']);
        foreach ([[1, 1], [99, 0], [1, 0]] as [$position, $unread]) {
            $this->call('Bob', 'POST', "/conversations/$id/read", ['position' => $position], 204);
            self::assertSame($unread, $this->call('Bob', 'GET', "/conversations/$id")['unread']);
        }

        $reply = $this->call('Bob', 'POST', "/conversations/$id/messages", ['body' => 'Here', 'replyTo' => $first['id']], 201);
        self::assertSame([3, $first['id'], true, $id], [$reply['position'], $reply['replyTo'], $reply['mine'], $reply['conversation']]);
        foreach ([self::UNKNOWN, 'nonsense'] as $wrong) {
            $this->call('Bob', 'POST', "/conversations/$id/messages", ['body' => 'Here', 'replyTo' => $wrong], 422);
        }
        $this->call('Bob', 'POST', "/conversations/$id/messages", ['body' => ' '], 422);
        $this->call('Bob', 'POST', "/conversations/$id/messages", [], 422);
        $this->call('Ada', 'POST', '/conversations', ['to' => [$this->ids['Bob'], self::UNKNOWN], 'body' => 'Hello', 'name' => 'Us'], 422);
        $this->call('Ada', 'POST', '/conversations', ['to' => ['nonsense', 3], 'body' => 'Hello', 'name' => 'Us'], 422);
    }

    public function testAMessageIsChangedByItsAuthorAndReactedToByAll(): void
    {
        $id = $this->start('Ada', ['Bob'], 'Hello');
        $message = self::string(self::rows($this->call('Ada', 'GET', "/conversations/$id/messages")['data'])[0]['id']);

        self::assertSame('Hello all', $this->call('Ada', 'PATCH', "/messages/$message", ['body' => 'Hello all'])['body']);
        $this->call('Bob', 'PATCH', "/messages/$message", ['body' => 'Mine'], 404);
        $this->call('Bob', 'DELETE', "/messages/$message", null, 404);

        $thumb = "/messages/$message/reactions/".rawurlencode('👍');
        $this->call('Bob', 'PUT', $thumb, null, 204);
        $this->call('Bob', 'PUT', $thumb, null, 204);
        $shown = self::rows($this->call('Ada', 'GET', "/conversations/$id/messages")['data'])[0];
        self::assertNotNull($shown['editedAt']);
        self::assertSame([['emoji' => '👍', 'mine' => false, 'members' => [['id' => $this->ids['Bob'], 'name' => 'Bob Smith']]]], $shown['reactions']);
        $this->call('Bob', 'PUT', "/messages/$message/reactions/".rawurlencode('<b>'), null, 422);
        $this->call('Bob', 'DELETE', $thumb, null, 204);

        $this->call('Ada', 'DELETE', "/messages/$message", null, 204);
        $shown = self::rows($this->call('Bob', 'GET', "/conversations/$id/messages")['data'])[0];
        self::assertSame(['', true, []], [$shown['body'], $shown['deleted'], $shown['reactions']]);
    }

    public function testAGroup(): void
    {
        $id = $this->start('Ada', ['Bob'], 'Welcome', 'Sales');
        self::assertSame($this->ids['Ada'], $this->call('Bob', 'GET', "/conversations/$id")['manager']);
        $this->call('Bob', 'PATCH', "/conversations/$id", ['name' => 'Ours'], 404);
        self::assertSame('Deals', $this->call('Ada', 'PATCH', "/conversations/$id", ['name' => 'Deals'])['title']);

        $this->call('Carl', 'GET', "/conversations/$id", null, 404);
        self::assertCount(3, self::rows($this->call('Bob', 'POST', "/conversations/$id/participants", ['members' => [$this->ids['Carl']]])['participants']));
        $this->call('Carl', 'GET', "/conversations/$id");
        $this->call('Bob', 'DELETE', "/conversations/$id/participants/".$this->ids['Carl'], null, 404);
        $this->call('Ada', 'DELETE', "/conversations/$id/participants/".$this->ids['Carl'], null, 204);
        $this->call('Carl', 'GET', "/conversations/$id", null, 404);
        $this->call('Bob', 'DELETE', "/conversations/$id/participants/".$this->ids['Bob'], null, 204);
        $this->call('Bob', 'GET', "/conversations/$id", null, 404);
    }

    public function testNobodyElseReachesAConversation(): void
    {
        $id = $this->start('Ada', ['Bob'], 'A secret');
        $message = self::string(self::rows($this->call('Ada', 'GET', "/conversations/$id/messages")['data'])[0]['id']);
        $calls = [
            ['GET', "/conversations/$id", null],
            ['PATCH', "/conversations/$id", ['name' => 'Mine']],
            ['POST', "/conversations/$id/participants", ['members' => [$this->ids['Carl']]]],
            ['DELETE', "/conversations/$id/participants/".$this->ids['Ada'], null],
            ['GET', "/conversations/$id/messages", null],
            ['GET', "/conversations/$id/messages?since=0", null],
            ['POST', "/conversations/$id/messages", ['body' => 'Hello']],
            ['POST', "/conversations/$id/read", ['position' => 1]],
            ['PATCH', "/messages/$message", ['body' => 'Changed']],
            ['DELETE', "/messages/$message", null],
            ['PUT', "/messages/$message/reactions/".rawurlencode('👍'), null],
        ];
        foreach (['Carl', 'Root'] as $name) {
            foreach ($calls as [$method, $path, $body]) {
                $problem = $this->call($name, $method, $path, $body, 404);
                self::assertStringNotContainsString('secret', self::string($problem['detail']));
            }
            self::assertSame([], $this->call($name, 'GET', '/conversations')['data']);
        }
    }

    public function testWhoMayCall(): void
    {
        // A token made without the choice, as those of before.
        $this->tokens['Old'] = $this->token('Ada', ApiKeyScope::Write, false);
        self::assertSame('This token was not given the messages.', $this->call('Old', 'GET', '/conversations', null, 403)['detail']);
        $this->call('Old', 'PATCH', '/messages/'.self::UNKNOWN, ['body' => 'Hello'], 403);

        $this->tokens['Reader'] = $this->token('Ada', ApiKeyScope::Read, true);
        $id = $this->start('Bob', ['Ada'], 'Hello');
        $this->call('Reader', 'GET', "/conversations/$id/messages");
        self::assertSame('This token reads only.', $this->call('Reader', 'POST', "/conversations/$id/messages", ['body' => 'Hi'], 403)['detail']);
        $this->call('Reader', 'POST', "/conversations/$id/read", ['position' => 1], 403);
        // Nor with the path encoded, which the router decodes.
        self::assertSame('This token was not given the messages.', $this->call('Old', 'GET', '/%63onversations', null, 403)['detail']);
        self::assertSame('This token reads only.', $this->call('Reader', 'POST', "/%63onversations/$id/messages", ['body' => 'Hi'], 403)['detail']);

        $this->tokens['Key'] = self::getContainer()->get(ApiKeyManager::class)->create('Sync', Permissions::SUPER_ADMIN_ROLE, null, null)->token;
        self::assertStringContainsString('not as a person', self::string($this->call('Key', 'GET', '/conversations', null, 403)['detail']));

        // The permission taken back, the token opens them no more.
        self::getContainer()->get(RbacManagerInterface::class)->revoke('ada@example.com', Permissions::MESSAGES);
        $this->call('Ada', 'GET', '/conversations', null, 403);
        $this->call('Ada', 'GET', "/conversations/$id/messages", null, 403);
    }

    public function testPagesAndWhatChanged(): void
    {
        $id = $this->start('Ada', ['Bob'], 'Message 1');
        foreach (range(2, 5) as $number) {
            $this->call('Ada', 'POST', "/conversations/$id/messages", ['body' => "Message $number"], 201);
        }

        $page = $this->call('Bob', 'GET', "/conversations/$id/messages?limit=2");
        self::assertSame(['Message 4', 'Message 5'], self::bodies($page));
        self::assertIsArray($page['meta']);
        self::assertSame(4, $page['meta']['next']);
        $revision = $page['meta']['revision'];
        self::assertIsInt($revision);
        self::assertSame(['Message 2', 'Message 3'], self::bodies($this->call('Bob', 'GET', "/conversations/$id/messages?limit=2&before=4")));
        $last = $this->call('Bob', 'GET', "/conversations/$id/messages?limit=2&before=2");
        self::assertSame(['Message 1'], self::bodies($last));
        self::assertSame(['revision' => $revision, 'next' => null], $last['meta']);
        self::assertSame([], $this->call('Bob', 'GET', "/conversations/$id/messages?before=1")['data']);

        // Nothing since, then an edit; from the start, in steps, each change once.
        self::assertSame(['data' => [], 'meta' => ['revision' => $revision]], $this->call('Bob', 'GET', "/conversations/$id/messages?since=$revision"));
        $first = self::string(self::rows($last['data'])[0]['id']);
        $this->call('Ada', 'PATCH', "/messages/$first", ['body' => 'Message 1, edited']);
        self::assertSame(['Message 1, edited'], self::bodies($this->call('Bob', 'GET', "/conversations/$id/messages?since=$revision")));
        $since = 0;
        $seen = [];
        do {
            $changes = $this->call('Bob', 'GET', "/conversations/$id/messages?limit=2&since=$since");
            self::assertIsArray($changes['meta']);
            $since = $changes['meta']['revision'];
            self::assertIsInt($since);
            array_push($seen, ...self::bodies($changes));
        } while ([] !== $changes['data']);
        self::assertSame(['Message 2', 'Message 3', 'Message 4', 'Message 5', 'Message 1, edited'], $seen);

        foreach (['limit=0', 'limit=101', 'before=0', 'since=-1', 'before=2&since=1'] as $wrong) {
            $this->call('Bob', 'GET', "/conversations/$id/messages?$wrong", null, 400);
        }
    }

    public function testNamesAreTheCallers(): void
    {
        $object = self::getContainer()->get(MetadataManagerInterface::class)->createObject('city', 'City', 'Cities');
        self::getContainer()->get(MetadataManagerInterface::class)->createField('city', 'name', 'text', 'Name');
        $record = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('city', ['name' => 'Rome']))->id;
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', Permissions::record('city', RecordAction::Read));
        $token = "@[record:$object:$record]";
        $id = $this->start('Ada', ['Bob'], "See $token and @[member:{$this->ids['Bob']}]");

        $message = self::rows($this->call('Ada', 'GET', "/conversations/$id/messages")['data'])[0];
        self::assertSame([
            ['token' => $token, 'kind' => 'record', 'id' => "$object:$record", 'name' => 'Rome', 'url' => "http://localhost/o/city/$record/edit"],
            ['token' => "@[member:{$this->ids['Bob']}]", 'kind' => 'member', 'id' => $this->ids['Bob'], 'name' => 'Bob Smith', 'url' => null],
        ], $message['references']);
        $message = self::rows($this->call('Bob', 'GET', "/conversations/$id/messages")['data'])[0];
        self::assertSame([null, 'Bob Smith'], array_column(self::rows($message['references']), 'name'));
        self::assertStringNotContainsString('Rome', (string) $this->client->getResponse()->getContent());
    }

    public function testTheLimitIsThePagesOne(): void
    {
        $id = $this->start('Ada', ['Bob'], 'Message 1');
        foreach (range(2, 30) as $number) {
            $this->call('Ada', 'POST', "/conversations/$id/messages", ['body' => "Message $number"], 201);
        }
        $this->call('Ada', 'POST', "/conversations/$id/messages", ['body' => 'One too many'], 429);
        $this->call('Bob', 'POST', "/conversations/$id/messages", ['body' => 'Mine'], 201);
    }

    private function token(string $name, ApiKeyScope $scope, bool $messages): string
    {
        return self::getContainer()->get(ApiKeyManager::class)->createPersonal('Chats', strtolower($name).'@example.com', $scope, 30, $messages)->token;
    }

    /**
     * @param list<string> $to
     */
    private function start(string $from, array $to, string $body, ?string $name = null): string
    {
        return self::string($this->call($from, 'POST', '/conversations', ['to' => array_map(fn (string $member): string => $this->ids[$member], $to), 'body' => $body, 'name' => $name], 201)['id']);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(string $as, string $method, string $path, ?array $body = null, int $status = 200): array
    {
        $this->client->request($method, '/api/v1'.$path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$as], 'CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), "$as $method $path: $content");

        return '' === $content ? [] : self::map(json_decode($content, true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return list<string>
     */
    private static function bodies(array $answer): array
    {
        return array_map(static fn (array $message): string => self::string($message['body']), self::rows($answer['data']));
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

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
