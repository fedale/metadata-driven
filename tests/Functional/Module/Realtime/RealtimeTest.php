<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Realtime;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\Notification\Contract\Dto\NotificationMessage;
use App\Module\Notification\Contract\NotifierInterface;
use App\Module\Realtime\Application\RealtimeHub;
use App\Module\Realtime\Contract\RealtimeInterface;
use App\Module\Realtime\Contract\RealtimeSignal;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\RecordedSignals;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The open pages told of what changed (phase 5 of docs/internal/messaging-plan.md): who is told of
 * what, and who may listen. The hub itself is tried with the production image.
 */
final class RealtimeTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    private RecordedSignals $signals;
    /** @var array<string, string> name => user id */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        $container->set(RealtimeInterface::class, $this->signals = new RecordedSignals());
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach (['Ada', 'Bob', 'Carl'] as $name) {
            $email = strtolower($name).'@example.com';
            $this->ids[$name] = $container->get(UserManagerInterface::class)->createUser($email, self::PASSWORD, $name, 'Smith');
            $container->get(RbacManagerInterface::class)->assign($email, Permissions::MESSAGES);
        }
    }

    public function testTheParticipantsAreToldOfEachChange(): void
    {
        $conversations = self::getContainer()->get(Conversations::class);
        $this->as('Ada');
        $id = $conversations->start([$this->ids['Bob']], 'Us', 'A secret');
        $this->assertTold(['Ada', 'Bob'], $id, 1);
        $message = $conversations->send($id, 'Another')->id;
        $this->assertTold(['Ada', 'Bob'], $id, 2);
        $conversations->edit($id, $message, 'Another one');
        $this->assertTold(['Ada', 'Bob'], $id, 3);
        $conversations->react($id, $message, '👍', true);
        $this->assertTold(['Ada', 'Bob'], $id, 4);
        $conversations->delete($id, $message);
        $this->assertTold(['Ada', 'Bob'], $id, 5);
        $conversations->rename($id, 'Them');
        $this->assertTold(['Ada', 'Bob'], $id, 5);

        // Who comes is told, and who goes, for the last time.
        $conversations->add($id, [$this->ids['Carl']]);
        $this->assertTold(['Ada', 'Bob', 'Carl'], $id, 5);
        $conversations->remove($id, $this->ids['Carl']);
        $this->assertTold(['Ada', 'Bob', 'Carl'], $id, 5);
        $conversations->send($id, 'Without Carl');
        $this->assertTold(['Ada', 'Bob'], $id, 6);
        $conversations->leave($id);
        $this->assertTold(['Ada', 'Bob'], $id, 0);
    }

    public function testANotificationIsToldToItsMembers(): void
    {
        self::getContainer()->get(NotifierInterface::class)->notify(['bob@example.com', 'nobody@example.com'], new NotificationMessage('A lead came in'));
        self::assertSame([['to' => [$this->ids['Bob']], 'signal' => RealtimeSignal::Notification, 'data' => []]], $this->signals->take());
    }

    public function testTheListIsRenewedForItsReader(): void
    {
        $this->as('Ada');
        $id = self::getContainer()->get(Conversations::class)->start([$this->ids['Bob']], null, 'Hello Bob');
        foreach (['Bob' => 1, 'Carl' => 0] as $name => $count) {
            $this->as($name);
            $this->client->request('GET', '/messages/list?current='.$id);
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('text/vnd.turbo-stream.html', (string) $this->client->getResponse()->headers->get('Content-Type'));
            self::assertSame($count, substr_count((string) $this->client->getResponse()->getContent(), 'Hello Bob'));
        }
        // Shown in a list, not read.
        self::assertSame(1, $this->unreadOf('Bob'));
    }

    public function testWhoMayListen(): void
    {
        // Without a hub, the pages don't try.
        $this->as('Ada');
        $this->client->request('GET', '/realtime');
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->client->disableReboot();
        $container = self::getContainer();
        $container->set(RealtimeHub::class, new RealtimeHub('http://hub', '', 'a secret', new MockHttpClient(), $container->get(CurrentWorkspace::class)));
        $this->client->request('GET', '/realtime');
        self::assertResponseRedirects();

        $this->as('Ada');
        self::assertSelectorExists('[data-controller="realtime"][data-realtime-url-value="/realtime"]');
        $this->client->request('GET', '/realtime');
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        $topic = '/workspaces/'.$container->get(CurrentWorkspace::class)->id().'/members/'.$this->ids['Ada'];
        self::assertSame(['url' => '/.well-known/mercure?match='.rawurlencode($topic), 'seconds' => 3600], $answer);
        $cookie = $this->client->getResponse()->headers->getCookies()[0];
        self::assertSame(['md_realtime', '/.well-known/mercure', null, true, 'strict'], [$cookie->getName(), $cookie->getPath(), $cookie->getDomain(), $cookie->isHttpOnly(), $cookie->getSameSite()]);
        $claims = json_decode((string) base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/'), true), true);
        self::assertIsArray($claims);
        self::assertStringContainsString((string) json_encode([['match' => $topic]]), (string) json_encode($claims['authorization_details']));
    }

    /**
     * @param list<string> $names
     */
    private function assertTold(array $names, string $id, int $revision): void
    {
        $to = array_map(fn (string $name): string => $this->ids[$name], $names);
        sort($to);
        self::assertSame([['to' => $to, 'signal' => RealtimeSignal::Conversation, 'data' => ['id' => $id, 'revision' => $revision]]], $this->signals->take());
    }

    private function unreadOf(string $name): int
    {
        return self::getContainer()->get(ConversationRepository::class)->unreadCount($this->ids[$name]);
    }

    private function as(string $name): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier(strtolower($name).'@example.com'));
        $this->client->request('GET', '/account');
    }
}
