<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Record\Application\Import\RecordImporter;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Contract\RecordTransitionsInterface;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\Engine\RunLog;
use App\Module\Workflow\Application\ManualRuns;
use App\Module\Workflow\Application\WorkflowManager;
use App\Tests\Support\ExamplePackage;
use App\Tests\Support\RunErrors;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Each path of the records' activity (phase 1 of docs/internal/audit-timeline-plan.md): a
 * workflow's run, an import, a package, a command, what a delete changes elsewhere, a
 * transition; and an object purged taking its lines with it.
 */
final class RecordActivityPathsTest extends KernelTestCase
{
    private RecordManagerInterface $records;

    protected function setUp(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('company', 'Company', 'Companies');
        $metadata->createField('company', 'name', 'text', 'Name', true, true);
        $metadata->createObject('label', 'Label', 'Labels');
        $metadata->createField('label', 'name', 'text', 'Name', true);
        $metadata->createObject('contact', 'Contact', 'Contacts');
        $metadata->createField('contact', 'full_name', 'text', 'Full name', true);
        $metadata->createField('contact', 'company', 'relation', 'Company', settings: ['target' => 'company', 'onDelete' => 'set_null', 'inverseName' => 'contacts', 'inverseLabel' => 'Contacts']);
        $metadata->createField('contact', 'tags', 'many_to_many', 'Tags', settings: ['target' => 'label', 'inverseName' => 'contacts', 'inverseLabel' => 'Contacts']);
        $metadata->createField('contact', 'stage', 'status', 'Stage', settings: [
            'states' => [['value' => 'lead', 'label' => 'Lead'], ['value' => 'client', 'label' => 'Client']],
            'transitions' => [['name' => 'win', 'label' => 'Win', 'from' => ['lead'], 'to' => 'client', 'roles' => []]],
        ]);
        $metadata->createObject('call', 'Call', 'Calls');
        $metadata->createField('call', 'subject', 'text', 'Subject', true);
        $metadata->createField('call', 'contact', 'relation', 'Contact', settings: ['target' => 'contact', 'onDelete' => 'cascade', 'inverseName' => 'calls', 'inverseLabel' => 'Calls']);
        $this->records = self::getContainer()->get(RecordManagerInterface::class);
    }

    public function testAWorkflowsWriteNamesItsRunAndWhoeverTriggeredIt(): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('owner@example.com', 'correct horse battery staple', 'Ada', 'Lovelace');
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(RbacManagerInterface::class)->assign('owner@example.com', Permissions::SUPER_ADMIN_ROLE);
        $this->signIn('owner@example.com');
        $manager = $container->get(WorkflowManager::class);
        $workflow = $manager->create('Rename', null, <<<'YAML'
            trigger: { on: manual, object: contact, label: Rename }
            steps:
              - { key: renamed, type: update_record, object: contact, id: '{{ $trigger.record.id }}', values: { full_name: 'Ada L.' } }
            YAML);
        $manager->activate($workflow);
        $ada = $this->records->create(new RecordInput('contact', ['full_name' => 'Ada']));

        $runs = $container->get(ManualRuns::class);
        $run = $runs->run($runs->get($workflow->getId()->toRfc4122()), $ada->id, []);
        self::assertSame(RunLog::COMPLETED, $run->status, (string) RunErrors::english($run->error));

        $line = $this->lines('contact', $ada->id)[0];
        self::assertSame([RecordWriteAction::Update, RecordActivityPath::Workflow, $run->id, 'Rename', 'owner@example.com'], [$line->action, $line->path, $line->pathRef, $line->pathLabel, $line->actor]);
    }

    public function testAnImportNamesItsFile(): void
    {
        $directory = sys_get_temp_dir().'/md-activity-'.bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory.'/contacts.csv', "full_name\nAda\n");
        try {
            self::getContainer()->get(RecordImporter::class)->import('contact', $directory.'/contacts.csv');
        } finally {
            unlink($directory.'/contacts.csv');
            rmdir($directory);
        }

        self::assertSame([['create', 'import', null, 'contacts.csv']], $this->paths('contact'));
    }

    public function testAPackagesSeedsNameThePackageAndItsVersion(): void
    {
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), ExamplePackage::DIRECTORY);

        self::assertSame([['create', 'package', 'acme/shop', 'acme/shop 1.0.0'], ['create', 'package', 'acme/shop', 'acme/shop 1.0.0']], $this->paths('category'));
    }

    public function testACommandsWritesNameTheCommand(): void
    {
        $events = self::getContainer()->get(EventDispatcherInterface::class);
        $command = new Command('acme:contacts');
        $input = new ArrayInput([]);
        $output = new NullOutput();
        $events->dispatch(new ConsoleCommandEvent($command, $input, $output), ConsoleEvents::COMMAND);
        $this->records->create(new RecordInput('contact', ['full_name' => 'Ada']));
        $events->dispatch(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS), ConsoleEvents::TERMINATE);
        // Once it ended, no one's again.
        $this->records->create(new RecordInput('contact', ['full_name' => 'Bea']));

        self::assertSame([['create', 'command', null, 'acme:contacts'], ['create', 'system', null, null]], $this->paths('contact'));
    }

    public function testADeleteNamesItselfOnWhatItChangedElsewhere(): void
    {
        $acme = $this->records->create(new RecordInput('company', ['name' => 'Acme']));
        $vip = $this->records->create(new RecordInput('label', ['name' => 'VIP']));
        $ada = $this->records->create(new RecordInput('contact', ['full_name' => 'Ada', 'company' => $acme->id, 'tags' => [$vip->id]]));
        $call = $this->records->create(new RecordInput('call', ['subject' => 'Hello', 'contact' => $ada->id]));
        $this->signIn($this->user('bruno@example.com'));

        $this->records->delete('company', $acme->id);
        $this->records->delete('label', $vip->id);
        $this->records->delete('contact', $ada->id);

        $registry = self::getContainer()->get(MetadataRegistryInterface::class);
        $contact = $registry->getObject('contact');
        [$deleted, $untagged, $cleared] = $this->lines('contact', $ada->id);
        self::assertSame([RecordActivityPath::Form, null], [$deleted->path, $deleted->pathRef]);
        self::assertSame([RecordWriteAction::Update, RecordActivityPath::Cascade, 'company:'.$acme->id, 'Acme', 'bruno@example.com'], [$cleared->action, $cleared->path, $cleared->pathRef, $cleared->pathLabel, $cleared->actor]);
        self::assertEquals([['field' => $contact->field('company')->id, 'name' => 'company', 'old' => $acme->id, 'new' => null]], $cleared->changes);
        self::assertSame([RecordActivityPath::Cascade, 'label:'.$vip->id, 'VIP'], [$untagged->path, $untagged->pathRef, $untagged->pathLabel]);
        self::assertEquals([['field' => $contact->field('tags')->id, 'name' => 'tags', 'added' => [], 'removed' => [$vip->id]]], $untagged->changes);
        // The call deleted with Ada.
        $gone = $this->lines('call', $call->id)[0];
        self::assertSame([RecordWriteAction::Delete, RecordActivityPath::Cascade, 'contact:'.$ada->id, 'Ada'], [$gone->action, $gone->path, $gone->pathRef, $gone->pathLabel]);
    }

    public function testATransitionIsNamedOnItsStatus(): void
    {
        $ada = $this->records->create(new RecordInput('contact', ['full_name' => 'Ada', 'stage' => 'lead']));
        self::getContainer()->get(RecordTransitionsInterface::class)->apply('contact', $ada->id, 'stage', 'win', asRole: true);

        $line = $this->lines('contact', $ada->id)[0];
        self::assertEquals([['name' => 'stage', 'old' => 'lead', 'new' => 'client', 'transition' => 'win']], array_map(static fn (array $change): array => array_diff_key($change, ['field' => true]), $line->changes));
    }

    public function testAnObjectPurgedTakesItsLinesWithIt(): void
    {
        $call = $this->records->create(new RecordInput('call', ['subject' => 'Hello']));
        $id = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('call')->id;
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->archiveObject('call');
        $metadata->purgeObject('call');

        self::assertSame([], self::getContainer()->get(RecordActivityLog::class)->ofRecord($id, $call->id));
    }

    /**
     * @return list<RecordActivity> newest first
     */
    private function lines(string $object, string $id): array
    {
        return self::getContainer()->get(RecordActivityLog::class)->ofRecord(self::getContainer()->get(MetadataRegistryInterface::class)->getObject($object)->id, $id);
    }

    /**
     * The object's lines, oldest first: action, path, its reference and its label.
     *
     * @return list<list<mixed>>
     */
    private function paths(string $object): array
    {
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT action, path, path_ref, path_label FROM core.record_activity WHERE object_name = ? ORDER BY changed_at, id', [$object]);

        return array_map(array_values(...), $rows);
    }

    private function user(string $email): string
    {
        self::getContainer()->get(UserManagerInterface::class)->createUser($email, 'correct horse battery staple', 'Bruno', 'Munari');

        return $email;
    }

    private function signIn(string $email): void
    {
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
