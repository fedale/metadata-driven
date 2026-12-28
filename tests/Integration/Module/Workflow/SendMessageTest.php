<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Workflow;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\Messaging\UI\ConversationPage;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\ActingUserInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Application\WorkflowTester;
use App\Module\Workflow\Domain\Exception\InvalidWorkflowDefinition;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use App\Tests\Support\CreatesRelatedObjects;
use App\Tests\Support\RunErrors;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * send_message: in the name of whoever activated the workflow (the owner), to the members and the
 * groups they may write to, and to no other. Clara and Carlo are clerks using the messages, Nora
 * is one who does not.
 */
final class SendMessageTest extends KernelTestCase
{
    use CreatesRelatedObjects;

    private const string OWNER = 'owner@example.com';

    private const string TOLD = <<<'YAML'
        trigger: { on: created, object: person, when: after }
        steps:
          - key: tell
            type: send_message
            to: [{ role: ROLE_CLERK }, { member: '{{ $user.email }}' }, { member: stranger@example.com }]
            text: '**New**: {{ $trigger.record.full_name }}'
            link: { object: person, id: '{{ $trigger.record.id }}' }
        YAML;

    /** @var array<string, string> email => user id */
    private array $ids = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createRelatedObjects($container);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $rbac = $container->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_CLERK', AuthItemType::ROLE);
        foreach ([self::OWNER, 'clara@example.com', 'carlo@example.com', 'nora@example.com'] as $email) {
            $this->ids[$email] = $container->get(UserManagerInterface::class)->createUser($email, 'correct horse battery staple');
            $rbac->assign($email, self::OWNER === $email ? Permissions::SUPER_ADMIN_ROLE : 'ROLE_CLERK');
        }
        $rbac->assign('clara@example.com', Permissions::MESSAGES);
        $rbac->assign('carlo@example.com', Permissions::MESSAGES);
        $this->signIn();
    }

    public function testWritesToEachMemberInTheNameOfWhoeverActivatedIt(): void
    {
        $this->activate(self::TOLD);
        $ada = $this->create('Ada **[x](https://evil.example)** @[member:'.$this->ids['nora@example.com'].'] <b>L</b> ada_l@x.it');

        self::assertSame('completed', $this->lastRun('status'), json_encode($this->lastRun('error')) ?: '');
        $person = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('person')->id;
        foreach (['clara@example.com', 'carlo@example.com'] as $email) {
            [$message] = $this->received($email);
            self::assertSame([$this->ids[self::OWNER], 'Told'], [$message->authorId, $message->workflow]);
            self::assertStringEndsWith("\n\n@[record:$person:$ada]", $message->body);
            // What the record holds is text: no emphasis, no link, no one mentioned.
            $html = $this->as($email, fn (): string => $this->page($message)['html']);
            self::assertStringContainsString('<strong>New</strong>: Ada **[x]', $html);
            self::assertStringContainsString('@[member:', $html);
            self::assertStringContainsString('&lt;b&gt;L&lt;/b&gt;', $html);
            self::assertStringContainsString('>ada_l@x.it<', $html);
            // An address is a link that shows where it goes.
            self::assertStringNotContainsString('>x</a>', $html);
            self::assertStringContainsString('>https://evil.example</a>', $html);
            // The clerks may not read the records: the name is not theirs.
            self::assertStringContainsString('Not available to you', $html);
        }
        // Nora does not use the messages, the stranger is no member; the owner does not write to themselves.
        self::assertSame(2, $this->sent());
        self::assertEquals(['recipients' => 2, 'left_out' => 2, 'sent' => true], $this->told());
    }

    public function testAFailedRunAndATestSendNothing(): void
    {
        $ada = $this->create('Ada');
        $run = self::getContainer()->get(WorkflowTester::class)->test('Told', self::TOLD, $ada);
        self::assertSame('completed', $run->status, (string) $run->error);
        self::assertSame(['recipients' => 2, 'left_out' => 2, 'sent' => false], $run->steps[0]['output']);

        $this->activate(self::TOLD."\n  - { key: stop, type: refuse, message: 'No.' }\n");
        $this->create('Grace');
        self::assertSame('failed', $this->lastRun('status'));
        self::assertSame(0, $this->sent());
    }

    public function testWritesInAGroupOfTheirs(): void
    {
        $conversations = self::getContainer()->get(Conversations::class);
        $group = $conversations->start([$this->ids['clara@example.com'], $this->ids['carlo@example.com']], 'Sales', 'Hello');
        $yaml = "trigger: { on: created, object: person, when: after }\nsteps: [{ key: tell, type: send_message, group: $group, text: 'New: {{ \$trigger.record.full_name }}' }]";
        $this->activate($yaml);
        // More than a member may write in a minute: these are not theirs.
        foreach (range(1, 31) as $number) {
            $this->create("Person $number");
        }
        self::assertSame(32, $this->sent());
        self::assertEquals(['recipients' => 2, 'left_out' => 0, 'sent' => true], $this->told());
        $conversations->send($group, 'Still within my limit');

        // Out of the group, the workflow writes there no more.
        $conversations->leave($group);
        $this->create('Late');
        self::assertSame('failed', $this->lastRun('status'));
        self::assertSame('owner@example.com, who activated the workflow, is not in the group it writes to.', RunErrors::english($this->lastRun('error')));
        self::assertSame(33, $this->sent());

        // Nor does one who is not in it activate it.
        $this->assertRefused($yaml, 'steps.0.group: It writes in your name, and you are in no group with this id.');
    }

    public function testWhoeverActivatedItMustUseTheMessagesStill(): void
    {
        $this->activate(self::TOLD);
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->revoke(self::OWNER, Permissions::SUPER_ADMIN_ROLE);
        $this->create('Ada');
        self::assertSame('failed', $this->lastRun('status'));
        self::assertSame('owner@example.com, who activated the workflow, may not use the messages.', RunErrors::english($this->lastRun('error')));
        self::assertSame(0, $this->sent());

        $this->signIn();
        $this->assertRefused(self::TOLD, 'steps.0.type: It writes in your name, and you may not use the messages');
    }

    public function testToMembersOrToAGroup(): void
    {
        $step = "trigger: { on: created, object: person, when: after }\nsteps: [{ key: tell, type: send_message, text: Hi%s }]";
        $this->assertRefused(\sprintf($step, ''), 'steps.0.to: Either to, a list of members, or group, one of yours.');
        $this->assertRefused(\sprintf($step, ", to: [{ role: ROLE_CLERK }], group: {$this->ids[self::OWNER]}"), 'steps.0.to: Either to');
        $this->assertRefused(\sprintf($step, ', group: Sales'), 'steps.0.group: The id of a group');
        $this->assertRefused(\sprintf($step, ", to: [{ field: '{{ \$trigger.record.city }}' }]"), 'steps.0.to.0: One of { role: … }, { member: … }, alone.');
    }

    private function signIn(): void
    {
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::OWNER);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function assertRefused(string $yaml, string $reason): void
    {
        try {
            $this->activate($yaml);
            self::fail('Refused.');
        } catch (InvalidWorkflowDefinition $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }
    }

    private function activate(string $yaml): void
    {
        $manager = self::getContainer()->get(WorkflowManager::class);
        $name = 'Told';
        for ($n = 2; null !== self::getContainer()->get(WorkflowRepository::class)->findByName($name); ++$n) {
            $name = "Told $n";
        }
        $manager->activate($manager->create($name, null, $yaml));
    }

    private function create(string $name): string
    {
        return self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('person', ['full_name' => $name]))->id;
    }

    /**
     * @return list<ChatMessage>
     */
    private function received(string $email): array
    {
        $repository = self::getContainer()->get(ConversationRepository::class);
        $summaries = $repository->ofMember($this->ids[$email], 10);
        self::assertCount(1, $summaries);
        self::assertSame(1, $summaries[0]->conversation->unread());

        return $repository->messages($summaries[0]->conversation->id, 1, 10);
    }

    /**
     * @return array{html: string}
     */
    private function page(ChatMessage $message): array
    {
        $conversation = self::getContainer()->get(Conversations::class)->get($message->conversationId);

        return ['html' => self::getContainer()->get(ConversationPage::class)->line($conversation, $message->position)[0]['html']];
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function as(string $email, callable $work): mixed
    {
        return self::getContainer()->get(ActingUserInterface::class)->actAs($email, $work);
    }

    private function sent(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT count(*) FROM core.message');
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function told(): mixed
    {
        $output = self::getContainer()->get(Connection::class)->fetchOne("SELECT s.output FROM core.workflow_run_step s JOIN core.workflow_run r ON r.id = s.run_id WHERE s.key = 'tell' ORDER BY r.started_at DESC LIMIT 1");
        self::assertIsString($output);

        return json_decode($output, true);
    }

    private function lastRun(string $column): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne(\sprintf('SELECT %s FROM core.workflow_run ORDER BY started_at DESC LIMIT 1', $column));
    }
}
