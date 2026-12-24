<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGroup;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\CreatesAccountObject;
use App\Tests\Support\CreatesRelatedObjects;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The records of an object searched on its fields, as a workflow's search does: each type
 * compared as itself, the first records in their order and how many there are in all.
 */
final class RecordSearchTest extends KernelTestCase
{
    use CreatesAccountObject;
    use CreatesRelatedObjects;

    private RecordFinderInterface $finder;

    /** @var array<string, string> name => id */
    private array $people = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createRelatedObjects($container);
        self::createAccountObject($container);
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createField('person', 'age', 'number', 'Age');
        $metadata->createField('person', 'born_on', 'date', 'Born on');
        $records = $container->get(RecordManagerInterface::class);
        foreach ([['Ada', 'Pisa', 36, '1815-12-10'], ['Bob', 'Roma', 7, '2018-01-02'], ['Carla', null, 52, null], ['Dario', 'pisa', 7, '2018-05-05']] as [$name, $city, $age, $born]) {
            $this->people[$name] = $records->create(new RecordInput('person', ['full_name' => $name, 'city' => $city, 'age' => $age, 'born_on' => $born]))->id;
        }
        $records->create(new RecordInput('pet', ['name' => 'Rex', 'owner' => $this->people['Ada']]));
        $records->create(new RecordInput('pet', ['name' => 'Tom', 'owner' => $this->people['Bob']]));
        $records->create(new RecordInput('account', ['username' => 'mario', 'password' => 'secret123', 'active' => false]));
        $this->finder = $container->get(RecordFinderInterface::class);
    }

    public function testReadsAFieldOfTheRecordARelationPointsAt(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->update($this->people['Bob'], new RecordInput('person', ['manager' => $this->people['Ada']]));
        $records->create(new RecordInput('pet', ['name' => 'Stray']));
        $records->create(new RecordInput('pet', ['name' => 'Fly', 'owner' => $this->people['Dario']]));

        $groups = fn (string $object, RecordGrouping $grouping): array => array_map(
            static fn (RecordGroup $group): array => [$group->value, $group->count],
            $this->finder->aggregate($object, [], grouping: $grouping)->groups,
        );
        self::assertSame([['Pisa', 1], ['Roma', 1], ['pisa', 1], [null, 1]], self::sorted($groups('pet', new RecordGrouping('city', via: 'owner'))));
        self::assertSame([['1815', 1], ['2018', 2], [null, 1]], $groups('pet', new RecordGrouping('born_on', 'year', sort: RecordGrouping::BY_GROUP, descending: false, via: 'owner')));
        // Of the same object: the manager's city, not the person's own.
        self::assertSame([['Pisa', 1], [null, 3]], self::sorted($groups('person', new RecordGrouping('city', via: 'manager'))));
        self::assertSame([[$this->people['Ada'], 1], [null, 3]], self::sorted($groups('pet', new RecordGrouping('manager', via: 'owner'))));

        $pets = fn (RecordFilter ...$filters): array => array_map(static fn (RecordOutput $pet): mixed => $pet->get('name'), $this->finder->search('pet', array_values($filters))->records);
        self::assertSame(['Tom', 'Fly'], $pets(new RecordFilter('age', 'lt', 10, 'owner')));
        self::assertSame(['Rex', 'Fly'], $pets(new RecordFilter('city', 'contains', 'PI', 'owner')));
        self::assertSame(['Stray'], $pets(new RecordFilter('city', 'empty', via: 'owner')));

        // Not a relation, or no such field.
        foreach ([['name', 'city'], ['nothing', 'city'], ['owner', 'nothing']] as [$via, $field]) {
            try {
                $this->finder->search('pet', [new RecordFilter($field, 'eq', 'Pisa', $via)]);
                self::fail('Refused: '.$via.'.'.$field);
            } catch (InvalidRecordSearch) {
            }
        }
    }

    /**
     * @param list<array{mixed, int}> $groups
     *
     * @return list<array{mixed, int}> by value, as bytes, none last
     */
    private static function sorted(array $groups): array
    {
        usort($groups, static fn (array $a, array $b): int => [null === $a[0], $a[0]] <=> [null === $b[0], $b[0]]);

        return $groups;
    }

    public function testComparesEachTypeAsItself(): void
    {
        self::assertSame(['Bob', 'Dario'], $this->names([new RecordFilter('age', 'lt', '10')]));
        self::assertSame(['Ada', 'Carla'], $this->names([new RecordFilter('age', 'between', [30, 60])]));
        self::assertSame(['Bob', 'Dario'], $this->names([new RecordFilter('born_on', 'gte', '2000-01-01')]));
        // Text: as written, or case ignored for contains and the like.
        self::assertSame(['Ada'], $this->names([new RecordFilter('city', 'eq', 'Pisa')]));
        self::assertSame(['Ada', 'Dario'], $this->names([new RecordFilter('city', 'starts_with', 'PI')]));
        self::assertSame(['Bob', 'Carla'], $this->names([new RecordFilter('city', 'not_contains', 'pisa')]));
        self::assertSame(['Carla'], $this->names([new RecordFilter('city', 'empty')]));
        self::assertSame(['Bob', 'Carla', 'Dario'], $this->names([new RecordFilter('city', 'neq', 'Pisa')]));
        self::assertSame(['Ada', 'Bob'], $this->names([new RecordFilter('id', 'in', [$this->people['Ada'], $this->people['Bob']])]));
        // All the filters hold.
        self::assertSame(['Dario'], $this->names([new RecordFilter('age', 'eq', 7), new RecordFilter('city', 'contains', 'is')]));

        $pets = $this->finder->search('pet', [new RecordFilter('owner', 'eq', $this->people['Ada'])]);
        self::assertSame(['Rex'], array_map(static fn (RecordOutput $pet): mixed => $pet->get('name'), $pets->records));
        self::assertSame(1, $this->finder->search('account', [new RecordFilter('active', 'eq', 'false')])->total);
    }

    public function testTakesTheFirstInItsOrderAndCountsThemAll(): void
    {
        $result = $this->finder->search('person', [new RecordFilter('city', 'not_empty')], 'age', true, 2);

        self::assertSame(3, $result->total);
        self::assertSame(['Ada', 'Bob'], array_map(static fn (RecordOutput $person): mixed => $person->get('full_name'), $result->records));
    }

    public function testRefusesWhatWouldFailTheQuery(): void
    {
        foreach ([
            [new RecordFilter('age', 'gt', 'many'), '"many" is no number, for "age".'],
            [new RecordFilter('born_on', 'eq', '2026-02-30'), '"2026-02-30" is no date (2026-12-31), for "born_on".'],
            [new RecordFilter('id', 'eq', 'nope'), '"nope" is no id, for "id".'],
            [new RecordFilter('nickname', 'eq', 'x'), 'Object "person" has no field "nickname".'],
            [new RecordFilter('city', 'like', 'x'), '"like" is no operator: one of eq, neq, lt, lte, gt, gte, contains, not_contains, starts_with, ends_with, in, between, empty, not_empty.'],
            [new RecordFilter('age', 'between', [1]), '"between" on "age" takes two values: the lowest and the highest.'],
        ] as [$filter, $message]) {
            try {
                $this->finder->search('person', [$filter]);
                self::fail($message);
            } catch (InvalidRecordSearch $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
        $this->expectExceptionMessage('Field "password" of "account" cannot be searched on: a many-to-many, rollup, file or password field.');
        $this->finder->search('account', [new RecordFilter('password', 'empty')]);
    }

    public function testCountsAndMeasures(): void
    {
        $measures = [new RecordMeasure('sum', 'age'), new RecordMeasure('avg', 'age'), new RecordMeasure('min', 'born_on'), new RecordMeasure('max', 'age')];
        $total = $this->finder->aggregate('person', [new RecordFilter('age', 'gt', 6)], $measures)->total;
        self::assertSame([4, ['sum.age' => 102, 'avg.age' => '25.5', 'min.born_on' => '1815-12-10', 'max.age' => 52]], [$total->count, $total->values]);

        // No record: nothing to add up.
        $none = $this->finder->aggregate('person', [new RecordFilter('age', 'gt', 100)], $measures);
        self::assertSame([0, null, []], [$none->total->count, $none->total->values['sum.age'], $none->groups]);
        self::assertSame(1, $this->finder->aggregate('person', [], term: 'carla')->total->count);
    }

    public function testGroups(): void
    {
        $sum = [new RecordMeasure('sum', 'age')];
        self::assertSame([['Pisa', 1, 36], ['Roma', 1, 7], ['pisa', 1, 7], [null, 1, 52]], $this->grouped(new RecordGrouping('city', sort: RecordGrouping::BY_GROUP, descending: false), $sum));
        self::assertSame([[null, 1, 52], ['Pisa', 1, 36]], $this->grouped(new RecordGrouping('city', sort: 'sum.age', limit: 2), $sum));
        self::assertTrue($this->finder->aggregate('person', [], $sum, new RecordGrouping('city', limit: 3))->more);
        self::assertFalse($this->finder->aggregate('person', [], $sum, new RecordGrouping('city', limit: 4))->more);
        self::assertSame([[7, 2, 14], [36, 1, 36], [52, 1, 52]], $this->grouped(new RecordGrouping('age'), $sum));

        foreach (['day' => '2018-01-02', 'week' => '2018-W01', 'month' => '2018-01', 'quarter' => '2018-Q1', 'year' => '2018'] as $period => $expected) {
            self::assertSame($expected, $this->grouped(new RecordGrouping('born_on', $period, sort: RecordGrouping::BY_GROUP, descending: false), [])[1][0]);
        }
        self::assertSame([[false, 1]], array_map(static fn (RecordGroup $group): array => [$group->value, $group->count], $this->finder->aggregate('account', [], grouping: new RecordGrouping('active'))->groups));
        $owners = $this->finder->aggregate('pet', [], grouping: new RecordGrouping('owner'))->groups;
        self::assertEqualsCanonicalizing([$this->people['Ada'], $this->people['Bob']], array_map(static fn (RecordGroup $group): mixed => $group->value, $owners));
    }

    /**
     * A moment falls on the day it is in the reader's time zone.
     */
    public function testAMomentIsGroupedInATimeZone(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->createField('person', 'seen_at', 'date', 'Seen at', settings: ['includeTime' => true]);
        self::getContainer()->get(RecordManagerInterface::class)->update($this->people['Ada'], new RecordInput('person', ['seen_at' => new \DateTimeImmutable('2026-01-31T23:30:00+00:00')]));

        $ada = [new RecordFilter('full_name', 'eq', 'Ada')];
        foreach (['UTC' => '2026-01', 'Europe/Rome' => '2026-02'] as $zone => $month) {
            self::assertSame($month, $this->finder->aggregate('person', $ada, grouping: new RecordGrouping('seen_at', 'month', $zone))->groups[0]->value);
        }
        self::assertSame('2026-01-31T23:30:00+00:00', $this->finder->aggregate('person', $ada, [new RecordMeasure('max', 'seen_at')])->total->values['max.seen_at']);
    }

    public function testRefusesWhatCannotBeMeasuredOrGrouped(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->createField('person', 'labels', 'tags', 'Labels');
        foreach ([
            [[new RecordMeasure('sum', 'city')], null, '"city" has no sum: it takes a number.'],
            [[new RecordMeasure('min', 'city')], null, '"city" has no min: it takes a number or a date.'],
            [[new RecordMeasure('avg', 'born_on')], null, '"born_on" has no avg: it takes a number.'],
            [[new RecordMeasure('max', 'id')], null, '"id" has no max: it takes a number or a date.'],
            [[new RecordMeasure('median', 'age')], null, '"median" is no function: one of sum, avg, min, max.'],
            [[], new RecordGrouping('id'), 'Every record has its own id: nothing to group by.'],
            [[], new RecordGrouping('labels'), 'Field "labels" of "person" holds several values: it cannot be grouped by.'],
            [[], new RecordGrouping('born_on'), '"born_on" is a date: grouped by a period.'],
            [[], new RecordGrouping('city', 'month'), '"city" is no date: it has no periods.'],
            [[], new RecordGrouping('born_on', 'decade'), '"decade" is no period: one of day, week, month, quarter, year.'],
            [[], new RecordGrouping('city', sort: 'sum.age'), 'The groups are not sorted by "sum.age": one of group, count.'],
        ] as [$measures, $grouping, $message]) {
            try {
                $this->finder->aggregate('person', [], $measures, $grouping);
                self::fail($message);
            } catch (InvalidRecordSearch $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    /**
     * @param list<RecordMeasure> $measures
     *
     * @return list<list<mixed>> value, count, then each measure
     */
    private function grouped(RecordGrouping $grouping, array $measures): array
    {
        return array_map(static fn (RecordGroup $group): array => [$group->value, $group->count, ...array_values($group->values)], $this->finder->aggregate('person', [], $measures, $grouping)->groups);
    }

    /**
     * @param list<RecordFilter> $filters
     *
     * @return list<mixed>
     */
    private function names(array $filters): array
    {
        return array_map(static fn (RecordOutput $person): mixed => $person->get('full_name'), $this->finder->search('person', $filters, 'full_name')->records);
    }
}
