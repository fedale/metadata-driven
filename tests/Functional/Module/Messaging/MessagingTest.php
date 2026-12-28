<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Messaging;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Application\Message\NotifyUnread;
use App\Module\Messaging\Application\UnreadNotice;
use App\Module\Messaging\Domain\Exception\MessagingRefused;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\Notification\Application\NotificationStore;
use App\Module\User\Application\Deletion\AccountDeletion;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The messages between members: ada, bob and carl hold messages.use; dan is a member without it, and
 * the admin a super admin nobody writes to.
 */
final class MessagingTest extends WebTestCase
{
    use SignsIn;

    private const string ADA = 'ada@example.com';
    private const string BOB = 'bob@example.com';
    private const string CARL = 'carl@example.com';
    private const string DAN = 'dan@example.com';
    private const string ADMIN = 'admin@example.com';

    private KernelBrowser $client;
    private ConversationRepository $repository;
    /** @var array<string, string> email => user id */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One kernel, as a worker's: the services called here act as who made the last request.
        $this->client->disableReboot();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $users = $container->get(UserManagerInterface::class);
        foreach ([self::ADA => 'Ada', self::BOB => 'Bob', self::CARL => 'Carl', self::DAN => 'Dan', self::ADMIN => 'Root'] as $email => $name) {
            $this->ids[$email] = $users->createUser($email, self::PASSWORD, $name, 'Smith');
            if (self::DAN !== $email) {
                $container->get(RbacManagerInterface::class)->assign($email, self::ADMIN === $email ? Permissions::SUPER_ADMIN_ROLE : Permissions::MESSAGES);
            }
        }
        $this->repository = $container->get(ConversationRepository::class);
    }

    public function testOneWritesAndTheOtherReadsAndReplies(): void
    {
        $this->as(self::ADA);
        $crawler = $this->client->request('GET', '/messages/new');
        // Not oneself, nor who may not read messages.
        self::assertSame(['Bob Smith', 'Carl Smith', 'Root Smith'], $crawler->filter('#conversation_to option')->each(static fn ($option): string => $option->text()));
        $form = $crawler->filter('form[name="conversation"]')->form();
        $this->client->submit($form, ['conversation[to]' => [$this->ids[self::BOB]], 'conversation[body]' => 'Hello **Bob**']);
        self::assertResponseStatusCodeSame(303);
        $url = (string) $this->client->getResponse()->headers->get('Location');
        $this->client->followRedirect();
        self::assertSelectorTextSame('.md-thread__header h2', 'Bob Smith');
        self::assertSelectorTextSame('.md-message__body strong', 'Bob');

        $this->as(self::BOB);
        self::assertSame(['unread' => 1], $this->unread());
        $this->client->request('GET', '/messages');
        self::assertSelectorTextContains('.md-conversation--unread .md-conversation__title', 'Ada Smith');
        self::assertSelectorTextSame('.md-conversation__last', 'Hello Bob');
        // A page fetched ahead is not read.
        $this->client->request('GET', $url, server: ['HTTP_X_SEC_PURPOSE' => 'prefetch']);
        self::assertSame(['unread' => 1], $this->unread());
        $crawler = $this->client->request('GET', $url);
        self::assertSame(['unread' => 0], $this->unread());

        $crawler = $this->client->request('GET', $url);
        $crawler = $this->client->click($crawler->filter('.md-message__actions a')->link());
        self::assertSelectorTextContains('.md-composer__reply', 'Hello Bob');
        $this->client->submit($crawler->filter('#message-form')->form(['message[body]' => 'Hello Ada']));
        self::assertResponseRedirects($url, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-message__quote', 'Hello Bob');

        // The same conversation, whoever writes next from the form.
        $this->as(self::CARL);
        $this->as(self::ADA);
        self::assertSame($this->idOf($url), $this->conversations()->start([$this->ids[self::BOB]], null, 'Again'));
    }

    public function testNobodyElseReadsAConversation(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'A secret');
        $message = $this->repository->messages($id, 1, 1)[0]->id;

        foreach ([self::CARL, self::ADMIN] as $email) {
            $this->as($email);
            foreach ([['GET', ''], ['POST', ''], ['GET', '/changes'], ['GET', '/group'], ['GET', "/$message/edit"], ['POST', "/$message/edit"], ['POST', "/$message/delete"], ['POST', "/$message/react"], ['POST', '/group/'.$this->ids[self::ADA].'/remove']] as [$method, $path]) {
                $this->client->request($method, '/messages/'.$id.$path, ['_token' => 'csrf-token']);
                self::assertResponseStatusCodeSame(404, $email.' '.$method.' '.$path);
            }
            $this->client->request('GET', '/messages');
            self::assertSelectorTextNotContains('main', 'secret');
        }
        // One of the two changes nothing of the other's.
        $this->as(self::BOB);
        foreach (["/$message/edit", "/$message/delete"] as $path) {
            $this->client->request('POST', '/messages/'.$id.$path, ['_token' => 'csrf-token']);
            self::assertResponseStatusCodeSame(404);
        }

        $this->as(self::DAN);
        foreach (['/messages', '/messages/new', '/messages/count', '/messages/'.$id] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('a[href="/messages"]');
    }

    public function testOneEditsAndDeletesTheirOwn(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'Frist');
        $message = $this->repository->messages($id, 1, 1)[0]->id;
        $this->conversations()->send($id, 'Second', $message);

        $crawler = $this->client->request('GET', "/messages/$id/$message/edit");
        $this->client->submit($crawler->filter('form[name="edit_message"]')->form(['edit_message[body]' => 'First']));
        self::assertResponseRedirects("/messages/$id?at=1#message-$message", 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame("#message-$message .md-message__body", 'First');
        self::assertSelectorTextContains("#message-$message .md-message__head", 'edited');

        $this->client->submit($crawler->filter("#message-$message form[action$='/delete']")->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains("#message-$message", 'Message deleted');
        self::assertSelectorTextContains('.md-message__quote', 'Message deleted');
        self::assertSelectorTextNotContains('main', 'First');
        self::assertSame('', self::getContainer()->get(Connection::class)->fetchOne('SELECT body FROM core.message WHERE id = ?', [$message]));
    }

    public function testAnOpenPageIsGivenWhatChanged(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'One');
        $first = $this->repository->messages($id, 1, 1)[0]->id;
        $this->client->request('GET', "/messages/$id/changes?revision=1&position=1");
        self::assertResponseStatusCodeSame(204);

        $this->conversations()->edit($id, $first, 'Uno');
        $second = $this->conversations()->send($id, 'Two')->id;
        $crawler = $this->client->request('GET', "/messages/$id/changes?revision=1&position=1");
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="replace" target="message-'.$first.'">', $content);
        self::assertMatchesRegularExpression('~<turbo-stream action="append" target="messages"><template><li id="message-'.$second.'"~', $content);
        self::assertStringNotContainsString('target="composer"', $content);

        // Sent from an open page: the same, and an empty composer.
        $token = $this->client->request('GET', "/messages/$id")->filter('#message__token')->attr('value');
        $this->client->request('POST', "/messages/$id", ['message' => ['body' => 'Three', 'reply_to' => '', '_token' => $token], 'revision' => 3, 'position' => 2], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Three', $content);
        self::assertStringNotContainsString('Uno', str_replace('md-conversation__last', '', $content));
        self::assertStringContainsString('target="composer"', $content);

        $this->client->request('POST', "/messages/$id", ['message' => ['body' => '  ', 'reply_to' => '', '_token' => $token], 'revision' => 4, 'position' => 3], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Write a message first.', (string) $this->client->getResponse()->getContent());
    }

    public function testAGroup(): void
    {
        $this->as(self::ADA);
        $crawler = $this->client->request('GET', '/messages/new');
        $form = $crawler->filter('form[name="conversation"]')->form();
        $crawler = $this->client->submit($form, ['conversation[to]' => [$this->ids[self::BOB], $this->ids[self::ADMIN]], 'conversation[body]' => 'Hi all']);
        self::assertStringContainsString('needs a name', $crawler->filter('main')->text());

        $id = $this->conversations()->start([$this->ids[self::BOB]], 'Sales', 'Hi all');
        $group = "/messages/$id/group";
        $crawler = $this->client->request('GET', $group);
        $this->client->submit($crawler->filter('form[name="group_rename"]')->form(['group_rename[name]' => 'Sellers']));
        self::assertResponseRedirects($group, 303);

        // Any of them adds, and who is added reads it all.
        $this->as(self::BOB);
        $crawler = $this->client->request('GET', $group);
        self::assertSelectorTextSame('main h2', 'Sellers');
        self::assertSelectorNotExists('form[name="group_rename"]');
        self::assertSame(['Carl Smith', 'Root Smith'], $crawler->filter('#group_add_to option')->each(static fn ($option): string => $option->text()));
        $this->client->submit($crawler->filter('form[name="group_add"]')->form(), ['group_add[to]' => [$this->ids[self::CARL]]]);
        self::assertResponseRedirects($group, 303);
        // But does not take others out.
        $this->client->request('POST', $group.'/'.$this->ids[self::CARL].'/remove', ['_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(404);

        $this->as(self::CARL);
        self::assertSame(['unread' => 1], $this->unread());
        $this->client->request('GET', '/messages/'.$id);
        self::assertSelectorTextContains('.md-message__body', 'Hi all');

        // Who made it leaves: the next one manages it.
        $this->as(self::ADA);
        $this->client->request('POST', $group.'/'.$this->ids[self::ADA].'/remove', ['_token' => 'csrf-token']);
        self::assertResponseRedirects('/messages', 303);
        $this->client->request('GET', '/messages/'.$id);
        self::assertResponseStatusCodeSame(404);
        $this->as(self::BOB);
        $this->client->request('POST', $group.'/'.$this->ids[self::CARL].'/remove', ['_token' => 'csrf-token']);
        self::assertResponseRedirects($group, 303);
        $this->client->request('GET', '/messages/'.$id);
        self::assertSelectorNotExists('#composer');
        $this->client->request('POST', $group.'/'.$this->ids[self::BOB].'/remove', ['_token' => 'csrf-token']);
        self::assertSame(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT count(*) FROM core.message WHERE conversation_id = ?', [$id]), 'The last one gone, it goes.');
    }

    public function testWhoDoesNotReadIsToldOnce(): void
    {
        self::getContainer()->get(UserManagerInterface::class)->changeLocale(self::BOB, 'it');
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB], $this->ids[self::CARL]], 'Sales', 'One');
        $this->conversations()->send($id, 'Two');
        $queued = $this->queued();
        $this->as(self::CARL);
        $this->client->request('GET', '/messages/'.$id);

        self::assertCount(2, $queued);
        $this->tell($queued);
        self::assertSame(['Ada Smith ha scritto in "Sales"'], $this->titles(self::BOB));
        self::assertSame([], $this->titles(self::CARL), 'Read in time.');
        self::assertSame([], $this->titles(self::ADA));

        // Not again until it is read.
        $this->as(self::ADA);
        $this->conversations()->send($id, 'Three');
        $this->tell($this->queued());
        self::assertCount(1, $this->titles(self::BOB));
        self::assertCount(1, $this->titles(self::CARL));
        $this->as(self::BOB);
        $this->client->request('GET', '/messages/'.$id);
        $this->as(self::ADA);
        $deleted = $this->conversations()->send($id, 'Four');
        $this->conversations()->delete($id, $deleted->id);
        $this->tell($this->queued());
        self::assertCount(1, $this->titles(self::BOB), 'Nothing to say of a message deleted.');
        $this->conversations()->send($id, 'Five');
        $this->tell($this->queued());
        self::assertCount(2, $this->titles(self::BOB));
    }

    public function testAMemberGoneAndAnAccountDeleted(): void
    {
        $this->as(self::ADA);
        $alone = $this->conversations()->start([$this->ids[self::BOB]], null, 'Only us');
        $id = $this->conversations()->start([$this->ids[self::BOB], $this->ids[self::CARL]], 'Sales', 'Hi');
        $this->as(self::BOB);
        $this->conversations()->send($id, 'From Bob');
        $users = self::getContainer()->get(UserManagerInterface::class);

        $users->removeFromWorkspace(self::BOB, self::getContainer()->get(CurrentWorkspace::class)->id());
        $this->as(self::ADA);
        $this->client->request('GET', '/messages/'.$alone);
        self::assertSelectorTextSame('.md-thread__header h2', 'Bob Smith');
        self::assertSelectorNotExists('#composer');

        self::getContainer()->get(AccountDeletion::class)->deleteByAdmin(self::BOB);
        $this->as(self::ADA);
        $this->client->request('GET', '/messages/'.$alone);
        self::assertSelectorTextSame('.md-thread__header h2', 'Deleted account');
        $this->client->request('GET', '/messages/'.$id);
        self::assertSelectorTextContains('#messages', 'From Bob');
        self::assertSelectorTextContains('#messages', 'Deleted account');

        self::getContainer()->get(AccountDeletion::class)->deleteByAdmin(self::ADA);
        self::assertSame([$id], self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT id FROM core.conversation'), 'Nobody was left in the other.');
    }

    public function testTheLimits(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'One');
        try {
            $this->conversations()->send($id, str_repeat('a', Conversations::MAX_TEXT + 1));
            self::fail('Too long.');
        } catch (MessagingRefused $e) {
            self::assertStringContainsString('5000 characters', $e->getMessage());
        }
        try {
            $this->conversations()->start([$this->ids[self::DAN]], null, 'Hi');
            self::fail('Dan reads no messages.');
        } catch (MessagingRefused $e) {
            self::assertSame('Choose who to write to.', $e->getMessage());
        }
        $this->expectExceptionObject(new \DomainException('Too many messages in a minute: wait a moment, then send it again.'));
        for ($i = 0; $i < 30; ++$i) {
            $this->conversations()->send($id, 'More');
        }
    }

    public function testReactions(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'Lunch?');
        $message = $this->repository->messages($id, 1, 1)[0]->id;
        $this->as(self::BOB);
        $crawler = $this->client->request('GET', '/messages/'.$id);
        $this->client->submit($crawler->filter('.md-reactions button[name="add"][value="👍"]')->form());
        self::assertResponseRedirects("/messages/$id?at=1#message-$message", 303);
        $react = "/messages/$id/$message/react";
        $stream = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];
        // Twice is once, and changes nothing.
        $this->client->request('POST', $react, ['_token' => 'csrf-token', 'add' => '👍'], server: $stream);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="message-'.$message.'"', (string) $this->client->getResponse()->getContent());
        self::assertSame(2, $this->conversations()->get($id)->revision);

        $this->as(self::ADA);
        self::assertSame(['unread' => 0], $this->unread(), 'A reaction is no message.');
        $this->client->request('GET', "/messages/$id/changes?revision=1&position=1");
        self::assertStringContainsString('title="Bob Smith"', (string) $this->client->getResponse()->getContent());
        $this->client->request('POST', $react, ['_token' => 'csrf-token', 'add' => '👍']);
        $crawler = $this->client->request('GET', '/messages/'.$id);
        self::assertSame('Bob Smith, Ada Smith', $crawler->filter('.md-reaction[aria-pressed="true"]')->attr('title'));
        $this->client->submit($crawler->filter('.md-reaction')->form());
        $crawler = $this->client->followRedirect();
        self::assertSame('Bob Smith', $crawler->filter('.md-reaction[aria-pressed="false"]')->attr('title'));

        foreach (['<b>', '🏴', ''] as $other) {
            $this->client->request('POST', $react, ['_token' => 'csrf-token', 'add' => $other]);
            $this->client->followRedirect();
            self::assertSelectorTextContains('body', 'Choose an emoji of the list.');
        }
        // Gone with the text.
        $this->conversations()->delete($id, $message);
        self::assertSame([], $this->repository->reactions([$message]));
        $this->client->request('POST', $react, ['_token' => 'csrf-token', 'add' => '👍']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testEarlierMessagesAreAPageAway(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'Number 1');
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("INSERT INTO core.message (id, workspace_id, conversation_id, author_id, position, revision, body, created_at) SELECT gen_random_uuid(), workspace_id, conversation_id, author_id, n, n, 'Number ' || n, created_at FROM core.message, generate_series(2, 120) n WHERE conversation_id = ?", [$id]);
        $connection->executeStatement('UPDATE core.conversation SET last_position = 120, revision = 120 WHERE id = ?', [$id]);

        $crawler = $this->client->request('GET', '/messages/'.$id);
        self::assertSame(['Number 71', 'Number 120'], $this->ends($crawler));
        $crawler = $this->client->clickLink('Earlier messages');
        self::assertSame(['Number 21', 'Number 70'], $this->ends($crawler));
        self::assertSelectorNotExists('[data-conversation-url-value]');
        $crawler = $this->client->clickLink('Earlier messages');
        self::assertSame(['Number 1', 'Number 20'], $this->ends($crawler));
        self::assertSelectorNotExists('a:contains("Earlier messages")');
        $crawler = $this->client->request('GET', "/messages/$id?at=15");
        self::assertContains('Number 15', $crawler->filter('.md-message__body')->each(static fn ($body): string => $body->text()));
        // An old one is quoted too.
        $old = $this->repository->messages($id, 60, 60)[0]->id;
        $this->client->request('GET', "/messages/$id?reply=$old");
        self::assertSelectorTextContains('.md-composer__reply', 'Number 60');
    }

    /**
     * @return array{string, string}
     */
    private function ends(\Symfony\Component\DomCrawler\Crawler $crawler): array
    {
        $bodies = $crawler->filter('.md-message__body');

        return [$bodies->first()->text(), $bodies->last()->text()];
    }

    private function as(string $email): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email));
        // The services called here, not through a page, act as them too.
        $this->client->request('GET', '/account');
    }

    private function conversations(): Conversations
    {
        return self::getContainer()->get(Conversations::class);
    }

    /**
     * @return array<string, int>
     */
    private function unread(): array
    {
        $this->client->request('GET', '/messages/count');
        /** @var array<string, int> $count */
        $count = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $count;
    }

    private function idOf(string $url): string
    {
        return basename($url);
    }

    /**
     * @return list<NotifyUnread> what was queued since the last time
     */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.delayed');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = array_values(array_filter(array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()), static fn (object $message): bool => $message instanceof NotifyUnread));
        $transport->reset();

        return $messages;
    }

    /**
     * @param list<NotifyUnread> $messages
     */
    private function tell(array $messages): void
    {
        foreach ($messages as $message) {
            self::getContainer()->get(UnreadNotice::class)($message);
        }
    }

    /**
     * @return list<string>
     */
    private function titles(string $email): array
    {
        return array_column(self::getContainer()->get(NotificationStore::class)->latest($email, 10), 'title');
    }
}
