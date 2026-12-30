<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\DeletedRecordsInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\Event\RecordWritten;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordRestoreRefused;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use App\Tests\Support\CreatesRelatedObjects;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Deleted records brought back, with those their deletion cascaded to (docs/history.md).
 */
final class DeletedRecordsTest extends KernelTestCase
{
    use CreatesRelatedObjects;

    private RecordManagerInterface $records;
    private RecordFinderInterface $finder;
    private DeletedRecordsInterface $deleted;

    protected function setUp(): void
    {
        self::createRelatedObjects(self::getContainer());
        $this->records = self::getContainer()->get(RecordManagerInterface::class);
        $this->finder = self::getContainer()->get(RecordFinderInterface::class);
        $this->deleted = self::getContainer()->get(DeletedRecordsInterface::class);
    }

    public function testARecordComesBackAsItWasWithALineInItsHistoryAndNoEvent(): void
    {
        $anna = $this->create('person', ['full_name' => 'Anna', 'city' => 'Rome']);
        $this->records->delete('person', $anna);
        $events = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(RecordWritten::class, static function (RecordWritten $event) use (&$events): void {
            $events[] = $event->action;
        });

        $restored = $this->deleted->restore('person', $anna);

        self::assertSame([0, 0], [$restored->with, $restored->left]);
        $record = $this->finder->find('person', $anna);
        self::assertSame(['Anna', 'Rome'], [$record?->get('full_name'), $record?->get('city')]);
        self::assertSame([], $events);
        $object = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('person');
        $lines = self::getContainer()->get(RecordActivityLog::class)->ofRecord($object->id, $anna);
        self::assertSame([RecordWriteAction::Restore, RecordWriteAction::Delete, RecordWriteAction::Create], array_map(static fn ($line): RecordWriteAction => $line->action, $lines));
        self::assertSame([], $lines[0]->changes);
    }

    public function testOnlyADeletedRecordComesBack(): void
    {
        $anna = $this->create('person', ['full_name' => 'Anna']);
        foreach ([$anna, '0190a1b2-0000-7000-8000-000000000000', 'nonsense'] as $id) {
            try {
                $this->deleted->restore('person', $id);
                self::fail(\sprintf('"%s" was brought back.', $id));
            } catch (RecordNotFound) {
            }
        }
        self::assertNotNull($this->finder->find('person', $anna));
    }

    public function testTheRecordsDeletedWithItComeBackAndTheOthersStay(): void
    {
        $rex = $this->create('pet', ['name' => 'Rex']);
        $first = $this->create('visit', ['notes' => 'First', 'pet' => $rex]);
        $second = $this->create('visit', ['notes' => 'Second', 'pet' => $rex]);
        $this->records->delete('visit', $first);
        // Deleted on its own a day before its pet.
        $this->deletedADayBefore('c_visit', $first);
        $this->records->delete('pet', $rex);

        $restored = $this->deleted->restore('pet', $rex);

        self::assertSame([1, 0], [$restored->with, $restored->left]);
        self::assertSame($rex, $this->finder->find('visit', $second)?->get('pet'));
        self::assertNull($this->finder->find('visit', $first));
    }

    public function testARecordWaitsForTheOneItBelongsTo(): void
    {
        $rex = $this->create('pet', ['name' => 'Rex']);
        $visit = $this->create('visit', ['notes' => 'First', 'pet' => $rex]);
        $this->records->delete('pet', $rex);

        try {
            $this->deleted->restore('visit', $visit);
            self::fail('A visit came back without its pet.');
        } catch (RecordRestoreRefused $e) {
            self::assertSame('This record cannot come back: its Pet, Rex, is deleted too. Bring that back first.', $e->getMessage());
        }
        self::assertNull($this->finder->find('visit', $visit));
    }

    public function testARelationToARecordDeletedSinceIsEmptied(): void
    {
        $anna = $this->create('person', ['full_name' => 'Anna']);
        $rex = $this->create('pet', ['name' => 'Rex', 'owner' => $anna]);
        $this->records->delete('pet', $rex);
        $this->records->delete('person', $anna);

        $this->deleted->restore('pet', $rex);

        $record = $this->finder->find('pet', $rex);
        self::assertNotNull($record);
        self::assertNull($record->get('owner'));
        $object = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet');
        $line = self::getContainer()->get(RecordActivityLog::class)->ofRecord($object->id, $rex, 1)[0];
        self::assertSame([['owner', $anna, null]], array_map(static fn (array $change): array => [$change['name'], $change['old'], $change['new']], $line->changes));
    }

    public function testRecordsPointingAtEachOtherComeBackTogether(): void
    {
        $anna = $this->create('person', ['full_name' => 'Anna']);
        $bruno = $this->create('person', ['full_name' => 'Bruno', 'manager' => $anna]);
        $this->records->update($anna, new RecordInput('person', ['manager' => $bruno]));
        $this->records->delete('person', $anna);

        self::assertSame(1, $this->deleted->restore('person', $anna)->with);
        self::assertSame($bruno, $this->finder->find('person', $anna)?->get('manager'));
        self::assertSame($anna, $this->finder->find('person', $bruno)?->get('manager'));
    }

    public function testOneDeletedWithItThatNeedsAnotherStaysDeleted(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->createField('visit', 'vet', 'relation', 'Vet', settings: ['target' => 'person', 'onDelete' => 'cascade']);
        $vet = $this->create('person', ['full_name' => 'Vera']);
        $rex = $this->create('pet', ['name' => 'Rex']);
        $visit = $this->create('visit', ['pet' => $rex, 'vet' => $vet]);
        $other = $this->create('visit', ['pet' => $rex]);
        $this->records->delete('pet', $rex);
        $this->records->delete('person', $vet);

        $restored = $this->deleted->restore('pet', $rex);

        self::assertSame([1, 1], [$restored->with, $restored->left]);
        self::assertNull($this->finder->find('visit', $visit));
        self::assertNotNull($this->finder->find('visit', $other));
    }

    public function testRefusedOnceAnotherRecordHasItsValues(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->addUniqueTogether('person', ['full_name', 'city']);
        $anna = $this->create('person', ['full_name' => 'Anna', 'city' => 'Rome']);
        $this->records->delete('person', $anna);
        $this->create('person', ['full_name' => 'Anna', 'city' => 'Rome']);

        $this->expectExceptionObject(RecordRestoreRefused::valuesTaken());
        $this->deleted->restore('person', $anna);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function create(string $object, array $values): string
    {
        return $this->records->create(new RecordInput($object, $values))->id;
    }

    private function deletedADayBefore(string $table, string $id): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(\sprintf("UPDATE data.%s SET deleted_at = deleted_at - INTERVAL '1 day' WHERE id = ?", $table), [$id]);
    }
}
