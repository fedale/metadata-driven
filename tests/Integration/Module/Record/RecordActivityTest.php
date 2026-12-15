<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\FieldType\Contract\Dto\FileUpload;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\RecordEventScopeInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Transaction\TransactionRunner;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The activity of the records (phase 0 of docs/internal/audit-timeline-plan.md): a line per
 * write, in its transaction, with the fields it changed.
 */
final class RecordActivityTest extends KernelTestCase
{
    private const string PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj << /Type /Catalog >> endobj\n";

    private RecordManagerInterface $records;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('tag', 'Tag', 'Tags');
        $metadata->createField('tag', 'name', 'text', 'Name', true);
        $metadata->createObject('contact', 'Contact', 'Contacts');
        $metadata->createField('contact', 'full_name', 'text', 'Full name', true);
        $metadata->createField('contact', 'salary', 'number', 'Salary', settings: ['decimals' => 2]);
        $metadata->createField('contact', 'born_on', 'date', 'Born on');
        $metadata->createField('contact', 'pin', 'password', 'PIN');
        $metadata->createField('contact', 'cv', 'file', 'CV', settings: ['accept' => 'application/pdf']);
        $metadata->createField('contact', 'tags', 'many_to_many', 'Tags', settings: ['target' => 'tag', 'inverseName' => 'contacts', 'inverseLabel' => 'Contacts']);
        $metadata->createField('contact', 'shout', 'formula', 'Shout', settings: ['expression' => 'upper({full_name})', 'returns' => 'text']);
        $this->records = self::getContainer()->get(RecordManagerInterface::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testACreateRecordsTheValuesGivenBySomeoneSignedIn(): void
    {
        $this->signIn('bruno@example.com');
        $vip = $this->records->create(new RecordInput('tag', ['name' => 'VIP']));
        $ada = $this->records->create(new RecordInput('contact', [
            'full_name' => 'Ada',
            'salary' => '1000.5',
            'born_on' => '1815-12-10',
            'pin' => 'secret-pin-1',
            'cv' => new FileUpload($this->file(), 'ada.pdf'),
            'tags' => [$vip->id],
        ]));

        [$line] = $this->lines('contact', $ada->id);
        self::assertSame([RecordWriteAction::Create, 'bruno@example.com', RecordActivityPath::Form, null], [$line->action, $line->actor, $line->path, $line->pathRef]);
        self::assertSame('contact', $line->objectName);
        $contact = $this->registry()->getObject('contact');
        self::assertSame($contact->id, $line->objectId);
        self::assertIsString($ada->values['cv'] ?? null);
        // No formula, nothing empty, the PIN as changed, the file by its name. Equal, not the
        // same: JSONB orders an entry's keys its own way.
        self::assertEquals([
            ['field' => $contact->field('full_name')->id, 'name' => 'full_name', 'new' => 'Ada'],
            ['field' => $contact->field('salary')->id, 'name' => 'salary', 'new' => '1000.50'],
            ['field' => $contact->field('born_on')->id, 'name' => 'born_on', 'new' => '1815-12-10'],
            ['field' => $contact->field('pin')->id, 'name' => 'pin', 'changed' => true],
            ['field' => $contact->field('cv')->id, 'name' => 'cv', 'new' => ['id' => $ada->values['cv'], 'name' => 'ada.pdf']],
            ['field' => $contact->field('tags')->id, 'name' => 'tags', 'added' => [$vip->id], 'removed' => []],
            // The system fields, true by default.
            ['field' => $contact->field('active')->id, 'name' => 'active', 'new' => true],
            ['field' => $contact->field('listed')->id, 'name' => 'listed', 'new' => true],
            ['field' => $contact->field('visible')->id, 'name' => 'visible', 'new' => true],
        ], $line->changes);
    }

    public function testAnUpdateRecordsTheFieldsItChangedFromWhatToWhat(): void
    {
        $vip = $this->records->create(new RecordInput('tag', ['name' => 'VIP']));
        $new = $this->records->create(new RecordInput('tag', ['name' => 'New']));
        $ada = $this->records->create(new RecordInput('contact', ['full_name' => 'Ada', 'salary' => '1000', 'tags' => [$new->id]]));

        // The salary given again as it is: no change. Nothing changed at all: no line.
        $this->records->update($ada->id, new RecordInput('contact', ['full_name' => 'Ada Lovelace', 'salary' => '1000.00', 'pin' => 'secret-pin-2', 'tags' => [$vip->id]]));
        $this->records->update($ada->id, new RecordInput('contact', ['full_name' => 'Ada Lovelace']));

        $lines = $this->lines('contact', $ada->id);
        self::assertSame([RecordWriteAction::Update, RecordWriteAction::Create], array_map(static fn (RecordActivity $line): RecordWriteAction => $line->action, $lines));
        self::assertEquals([
            ['name' => 'full_name', 'old' => 'Ada', 'new' => 'Ada Lovelace'],
            ['name' => 'pin', 'changed' => true],
            ['name' => 'tags', 'added' => [$vip->id], 'removed' => [$new->id]],
        ], array_map(static fn (array $change): array => array_diff_key($change, ['field' => true]), $lines[0]->changes));
        // No one signed in: the system's.
        self::assertSame([null, RecordActivityPath::System], [$lines[0]->actor, $lines[0]->path]);
    }

    public function testADeleteRecordsTheDeleteAlone(): void
    {
        $ada = $this->records->create(new RecordInput('contact', ['full_name' => 'Ada']));
        $this->records->delete('contact', $ada->id);

        $lines = $this->lines('contact', $ada->id);
        self::assertSame([RecordWriteAction::Delete, []], [$lines[0]->action, $lines[0]->changes]);
    }

    public function testAWorkflowsQuietWriteAndAPackagesAreRecordedToo(): void
    {
        $scope = self::getContainer()->get(RecordEventScopeInterface::class);
        $ada = $scope->asRun('0193f1d6-0000-7000-8000-000000000001', 1, false, fn () => $this->records->create(new RecordInput('contact', ['full_name' => 'Ada'])));
        $bea = $scope->withoutEvents(fn () => $this->records->create(new RecordInput('contact', ['full_name' => 'Bea'])));

        $line = $this->lines('contact', $ada->id)[0];
        self::assertSame([RecordActivityPath::Workflow, '0193f1d6-0000-7000-8000-000000000001'], [$line->path, $line->pathRef]);
        self::assertSame(RecordActivityPath::Package, $this->lines('contact', $bea->id)[0]->path);
    }

    public function testAWriteRolledBackLeavesNoLine(): void
    {
        $id = null;
        try {
            self::getContainer()->get(TransactionRunner::class)->run(function () use (&$id): never {
                $id = $this->records->create(new RecordInput('contact', ['full_name' => 'Ada']))->id;

                throw new \RuntimeException('Rolled back.');
            });
        } catch (\RuntimeException) {
        }

        self::assertIsString($id);
        self::assertSame([], $this->lines('contact', $id));
    }

    public function testTheGcDeletesTheOlderLines(): void
    {
        $ada = $this->records->create(new RecordInput('contact', ['full_name' => 'Ada']));
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('record-activity:gc'));

        $tester->execute(['--days' => '1']);
        $tester->assertCommandIsSuccessful();
        self::assertCount(1, $this->lines('contact', $ada->id));

        self::assertSame(1, self::getContainer()->get(RecordActivityLog::class)->deleteOlderThan(new \DateTimeImmutable('+1 minute')));
        self::assertSame([], $this->lines('contact', $ada->id));
    }

    /**
     * @return list<RecordActivity> newest first
     */
    private function lines(string $object, string $id): array
    {
        return self::getContainer()->get(RecordActivityLog::class)->ofRecord($this->registry()->getObject($object)->id, $id);
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }

    private function signIn(string $email): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser($email, 'correct horse battery staple', 'Bruno', 'Munari');
        $user = $container->get(UserProvider::class)->loadUserByIdentifier($email);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function file(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'md-file-');
        file_put_contents($path, self::PDF);

        return $this->paths[] = $path;
    }
}
