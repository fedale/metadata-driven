<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\Exception\TransitionRefused;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordLookupInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Contract\RecordTransitionsInterface;
use App\Module\Record\UI\Import\ImportColumns;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Message\Message;
use App\Shared\Message\MessageTranslator;
use Fedale\GridviewBundle\DataSource\FilterCriterion;
use Fedale\GridviewBundle\DataSource\FilterOperator;
use Fedale\GridviewBundle\DataSource\GridQuery;
use Fedale\GridviewBundle\DataSource\SortDirection;
use Fedale\GridviewBundle\DataSource\SortOrder;
use Fedale\RbacBundle\Contract\ItemStorageInterface;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A field restricted beyond its object's rights (phase 1 of
 * docs/internal/field-permissions-plan.md): its permissions made and kept in step, the rules of
 * a restriction, and the records read and written as a user with and without them.
 *
 * Employees with a salary, a yearly cost computed from it, in departments whose payroll sums
 * the salaries.
 */
final class FieldRestrictionTest extends KernelTestCase
{
    private const array READER = ['record.employee.read', 'record.department.read'];

    protected function setUp(): void
    {
        $metadata = $this->metadata();
        $metadata->createObject('department', 'Department', 'Departments');
        $metadata->createField('department', 'name', 'text', 'Name', required: true);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'enabled', 'boolean', 'Enabled', required: true, settings: ['default' => true]);
        $metadata->createField('employee', 'yearly', 'formula', 'Yearly cost', settings: ['expression' => '{salary} * 12', 'returns' => 'number']);
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department', 'inverseName' => 'employees']);
        $metadata->createField('department', 'payroll', 'rollup', 'Payroll', settings: ['source' => 'employee.department', 'function' => 'sum', 'field' => 'salary']);

        $records = $this->records();
        $sales = $records->create(new RecordInput('department', ['name' => 'Sales']))->id;
        $records->create(new RecordInput('employee', ['name' => 'Ada', 'salary' => 3000, 'department' => $sales]));
        $records->create(new RecordInput('employee', ['name' => 'Bruno', 'salary' => 2000, 'department' => $sales]));
    }

    public function testARestrictionMakesTheFieldsPermissionsAndLiftingItRemovesThem(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        self::assertSame([true, true], $this->fieldPermissions('employee', 'salary'));

        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Write);
        self::assertSame([false, true], $this->fieldPermissions('employee', 'salary'), 'Read by anyone: no read permission.');

        $this->metadata()->restrictField('employee', 'salary', null);
        self::assertSame([false, false], $this->fieldPermissions('employee', 'salary'));
    }

    public function testThePermissionsFollowTheFieldAndItsObject(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        $this->rbac()->assign('ada@example.com', Permissions::field('employee', 'salary', FieldAction::Read));

        $this->metadata()->renameField('employee', 'salary', 'pay');
        $this->metadata()->renameObject('employee', 'staff');

        self::assertSame([true, true], $this->fieldPermissions('staff', 'pay'));
        self::assertSame([false, false], $this->fieldPermissions('employee', 'salary'));
        self::assertTrue(self::getContainer()->get(AccessCheckerInterface::class)->userHolds('ada@example.com', Permissions::field('staff', 'pay', FieldAction::Read)), 'Whoever held it keeps it.');
        self::assertSame(FieldRestriction::Read, $this->registry()->getObject('staff')->field('pay')->restriction);
    }

    public function testRefusesWhatARestrictionWouldBreak(): void
    {
        self::assertSame('Field "yearly" cannot be restricted: it is computed, nobody writes it: restrict it for reading.', $this->refusal(fn () => $this->metadata()->restrictField('employee', 'yearly', FieldRestriction::Write)));
        self::assertSame('Field "name" cannot be restricted: it is required: whoever may create records must fill it in. Give it a default first.', $this->refusal(fn () => $this->metadata()->restrictField('employee', 'name', FieldRestriction::Write)));
        // Required with a default: who can't write it gets the default.
        $this->metadata()->restrictField('employee', 'enabled', FieldRestriction::Write);
        self::assertSame('Field "enabled" cannot be restricted: it is required and restricted: whoever may create records but not write it takes its default. Lift the restriction before taking the default away.', $this->refusal(fn () => $this->metadata()->configureFieldSettings('employee', 'enabled', ['default' => false])));

        $this->metadata()->createField('department', 'code', 'text', 'Code');
        $this->metadata()->configureLabel('department', 'code');
        self::assertSame('Field "code" cannot be restricted: it names the records of "department" wherever a relation points at them: choose another label field first.', $this->refusal(fn () => $this->metadata()->restrictField('department', 'code', FieldRestriction::Read)));
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        self::assertSame('Field "salary" of "employee" is restricted for reading: it cannot name the records, which everyone reading the object sees. Lift its restriction first.', $this->refusal(fn () => $this->metadata()->configureLabel('employee', 'salary')));
    }

    public function testWhatIsComputedFromARestrictedFieldIsRestrictedAsMuch(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);

        $registry = $this->registry();
        self::assertSame(['employee.salary'], $registry->getObject('employee')->field('yearly')->readGuards);
        self::assertSame(['employee.salary'], $registry->getObject('department')->field('payroll')->readGuards);
        self::assertSame([], $registry->getObject('employee')->field('name')->readGuards);
    }

    public function testAUserWithoutTheReadPermissionSeesNeitherTheFieldNorWhatIsComputedFromIt(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        $this->signInWith(self::READER);

        $ada = $this->employee('Ada');
        self::assertSame(['name', 'enabled', 'department', 'active', 'listed', 'visible'], array_keys($ada->values));
        self::assertSame(['Ada', 'Bruno'], array_column($this->grid('employee'), 'name'));
        self::assertArrayNotHasKey('salary', $this->grid('employee')[0]);
        self::assertArrayNotHasKey('yearly', $this->grid('employee')[0]);
        self::assertArrayNotHasKey('payroll', $this->grid('department')[0]);
        // A filter or a sort would tell the value by elimination.
        $this->assertGridRefused(fn () => $this->grid('employee', [new FilterCriterion('salary', FilterOperator::Gt, 2500)]));
        $this->assertGridRefused(fn () => $this->grid('employee', [], 'yearly'));
        // So would a search or a lookup by value, although the records leave the field out.
        $finder = self::getContainer()->get(RecordFinderInterface::class);
        $this->assertGridRefused(fn () => $finder->search('employee', [new RecordFilter('salary', 'gt', 2500)]));
        $this->assertGridRefused(fn () => $finder->search('employee', [], 'yearly'));
        $this->assertGridRefused(fn () => $finder->findBy('employee', 'salary', '3000'));
        self::assertSame(2, $finder->search('employee', [new RecordFilter('name', 'neq', 'Carla')])->total);
    }

    public function testAUserWithTheReadPermissionSeesItAll(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        $this->signInWith([...self::READER, Permissions::field('employee', 'salary', FieldAction::Read)]);

        self::assertEquals(3000, $this->employee('Ada')->get('salary'));
        self::assertEquals(36000, $this->employee('Ada')->get('yearly'));
        self::assertSame(['Ada'], array_column($this->grid('employee', [new FilterCriterion('salary', FilterOperator::Gt, 2500)]), 'name'));
        self::assertEquals(5000, $this->grid('department')[0]['payroll'] ?? null);
    }

    public function testWithNoOneSignedInNothingIsRestricted(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);

        self::assertEquals(3000, $this->employee('Ada')->get('salary'));
    }

    public function testAnUnwritableFieldIsRefusedByName(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Write);
        $this->signInWith([...self::READER, 'record.employee.create', 'record.employee.update']);
        $ada = $this->employee('Ada');

        self::assertEquals(3000, $ada->get('salary'), 'Restricted for writing only: read by anyone.');
        self::assertSame(['salary' => ['You may not change this field.']], $this->writeErrors(fn () => $this->records()->update($ada->id, new RecordInput('employee', ['salary' => 9000]))));
        self::assertSame(['salary' => ['You may not change this field.']], $this->translated($this->records()->check(new RecordInput('employee', ['name' => 'Carla', 'salary' => 1]))));
        // What they may write is written, the salary kept.
        $this->records()->update($ada->id, new RecordInput('employee', ['name' => 'Ada L.']));
        self::assertEquals(3000, $this->employee('Ada L.')->get('salary'));
        // Who may create records but not write a restricted field: it takes its default.
        $this->metadata()->restrictField('employee', 'enabled', FieldRestriction::Write);
        self::assertTrue($this->records()->create(new RecordInput('employee', ['name' => 'Carla']))->get('enabled'));
    }

    public function testTheWritePermissionWritesIt(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        $this->signInWith([...self::READER, 'record.employee.update', Permissions::field('employee', 'salary', FieldAction::Write)]);
        $ada = $this->employee('Ada');

        // Restricted for reading: writing it takes reading it too.
        self::assertSame(['salary' => ['You may not change this field.']], $this->writeErrors(fn () => $this->records()->update($ada->id, new RecordInput('employee', ['salary' => 9000]))));
        $this->rbac()->assign('bruno@example.com', Permissions::field('employee', 'salary', FieldAction::Read));
        $this->records()->update($ada->id, new RecordInput('employee', ['salary' => 9000]));
        self::assertEquals(9000, $this->employee('Ada')->get('salary'));
    }

    public function testALabelNeverReadsARestrictedFieldThroughAFormulaOrARollup(): void
    {
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);

        self::assertSame('Field "yearly" of "employee" names the records and would read "employee.salary", which is restricted for reading: everyone reading the object sees the label. Choose another label field, or lift the restriction first.', $this->refusal(fn () => $this->metadata()->configureLabel('employee', 'yearly')));
        // A rollup reads the fields of another object.
        self::assertSame('Field "payroll" of "department" names the records and would read "employee.salary", which is restricted for reading: everyone reading the object sees the label. Choose another label field, or lift the restriction first.', $this->refusal(fn () => $this->metadata()->configureLabel('department', 'payroll')));

        // The other way round: the label first, then the restriction, of another object too.
        $this->metadata()->restrictField('employee', 'salary', null);
        $this->metadata()->configureLabel('department', 'payroll');
        self::assertSame('Field "salary" cannot be restricted: it names the records of "department" wherever a relation points at them: choose another label field first.', $this->refusal(fn () => $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read)));

        // Or a formula used as the label changed to read the restricted field.
        $this->metadata()->configureLabel('department', 'name');
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        $this->metadata()->createField('employee', 'grade', 'formula', 'Grade', settings: ['expression' => '1', 'returns' => 'number']);
        $this->metadata()->configureLabel('employee', 'grade');
        self::assertSame('Field "grade" of "employee" names the records and would read "employee.salary", which is restricted for reading: everyone reading the object sees the label. Choose another label field, or lift the restriction first.', $this->refusal(fn () => $this->metadata()->configureFieldSettings('employee', 'grade', ['expression' => '{salary} / 1000'])));

        // A label that read it already blocks no unrelated change.
        $this->metadata()->restrictField('employee', 'enabled', FieldRestriction::Write);
        self::assertSame(FieldRestriction::Write, $this->registry()->getObject('employee')->field('enabled')->restriction);
    }

    public function testAConditionEmptiesNoFieldTheUserMayNotWrite(): void
    {
        $this->metadata()->createField('employee', 'contractor', 'boolean', 'Contractor', required: true, settings: ['default' => false]);
        $this->metadata()->createField('employee', 'rate', 'number', 'Hourly rate');
        $this->metadata()->configureFieldCondition('employee', 'rate', 'contractor', ['true']);
        $carla = $this->records()->create(new RecordInput('employee', ['name' => 'Carla', 'contractor' => true, 'rate' => 50]));
        $this->metadata()->restrictField('employee', 'rate', FieldRestriction::Write);
        $this->signInWith([...self::READER, 'record.employee.update']);

        // No longer a contractor, the rate would go: an indirect write of it.
        $error = ['contractor' => ['This change would empty a field you may not change.']];
        self::assertSame($error, $this->writeErrors(fn () => $this->records()->update($carla->id, new RecordInput('employee', ['contractor' => false]))));
        self::assertSame($error, $this->translated($this->records()->check(new RecordInput('employee', ['contractor' => false]), $carla->id)));
        self::assertEquals(50, $this->employee('Carla')->get('rate'));
        // A field that did not apply holds nothing to lose; the other fields are written.
        $ada = $this->employee('Ada');
        $this->records()->update($ada->id, new RecordInput('employee', ['contractor' => true]));
        $this->records()->update($ada->id, new RecordInput('employee', ['name' => 'Ada L.']));
        self::assertTrue($this->employee('Ada L.')->get('contractor'));

        $this->rbac()->assign('bruno@example.com', Permissions::field('employee', 'rate', FieldAction::Write));
        $this->records()->update($carla->id, new RecordInput('employee', ['contractor' => false]));
        self::assertNull($this->employee('Carla')->get('rate'));
    }

    public function testACheckTellsNothingButTheRefusalOfAnUnwritableField(): void
    {
        $this->metadata()->createField('employee', 'badge', 'text', 'Badge', unique: true);
        $this->records()->create(new RecordInput('employee', ['name' => 'Carla', 'badge' => 'B-1']));
        $this->metadata()->restrictField('employee', 'badge', FieldRestriction::Read);
        $this->signInWith([...self::READER, 'record.employee.create']);

        // Validated, "This value is already used." would tell that B-1 is a badge.
        self::assertSame(['badge' => ['You may not change this field.']], $this->translated($this->records()->check(new RecordInput('employee', ['name' => 'Dario', 'badge' => 'B-1']))));
    }

    public function testWhichRecordsPointAtATargetIsTheValueOfTheRelation(): void
    {
        $this->metadata()->restrictField('employee', 'department', FieldRestriction::Read);
        $finder = self::getContainer()->get(RecordFinderInterface::class);
        $salesId = $finder->findBy('department', 'name', 'Sales')->id ?? self::fail('No Sales.');
        $this->signInWith(self::READER);

        $this->assertGridRefused(fn () => $finder->findReferencing('employee', 'department', $salesId));
        self::assertSame([], array_map(static fn ($group): string => $group->objectName.'.'.$group->fieldName, $finder->referencing('department', $salesId)));

        $this->rbac()->assign('bruno@example.com', Permissions::field('employee', 'department', FieldAction::Read));
        self::assertCount(2, $finder->findReferencing('employee', 'department', $salesId));
        self::assertSame(['employee.department'], array_map(static fn ($group): string => $group->objectName.'.'.$group->fieldName, $finder->referencing('department', $salesId)));
    }

    public function testTheImportOffersNoFieldTheUserMayNotWriteNorMatchesOnOneTheyMayNotRead(): void
    {
        $this->metadata()->createField('department', 'code', 'text', 'Code', unique: true);
        $this->metadata()->restrictField('employee', 'salary', FieldRestriction::Read);
        $this->metadata()->restrictField('employee', 'enabled', FieldRestriction::Write);
        $this->metadata()->restrictField('department', 'code', FieldRestriction::Read);
        $this->signInWith([...self::READER, 'record.employee.create']);
        $columns = self::getContainer()->get(ImportColumns::class);
        $employee = $this->registry()->getObject('employee');

        self::assertSame(['name', 'department', 'active', 'listed', 'visible'], array_keys($columns->fields($employee)));
        // Matching the cells against the codes would tell which codes exist.
        self::assertArrayNotHasKey('code', $columns->matchableFields($employee->field('department')));
    }

    public function testALookupFiltersOnNoRelationTheUserMayNotRead(): void
    {
        $this->metadata()->restrictField('employee', 'department', FieldRestriction::Read);
        $sales = self::getContainer()->get(RecordFinderInterface::class)->findBy('department', 'name', 'Sales')->id ?? self::fail('No Sales.');
        $this->signInWith(self::READER);
        $lookup = self::getContainer()->get(RecordLookupInterface::class);

        $this->assertGridRefused(fn () => $lookup->search('employee', '', 20, ['department' => $sales]));
        self::assertCount(2, $lookup->search('employee', ''));
    }

    public function testATransitionChangesNoStatusTheUserMayNotWrite(): void
    {
        $this->metadata()->createField('employee', 'state', 'status', 'State', settings: [
            'states' => [['value' => 'hired', 'label' => 'Hired'], ['value' => 'left', 'label' => 'Left']],
            'transitions' => [['name' => 'leave', 'label' => 'Leave', 'from' => ['hired'], 'to' => 'left', 'roles' => []]],
        ]);
        // Created with the status: in its first state.
        $dora = $this->records()->create(new RecordInput('employee', ['name' => 'Dora']));
        $this->metadata()->restrictField('employee', 'state', FieldRestriction::Write);
        $this->signInWith([...self::READER, 'record.employee.update']);
        $transitions = self::getContainer()->get(RecordTransitionsInterface::class);

        self::assertSame([], $transitions->available('employee', $dora));
        try {
            $transitions->apply('employee', $dora->id, 'state', 'leave');
            self::fail('The transition was taken.');
        } catch (TransitionRefused) {
        }

        $this->rbac()->assign('bruno@example.com', Permissions::field('employee', 'state', FieldAction::Write));
        self::assertSame(['leave'], array_column($transitions->available('employee', $dora), 'name'));
        self::assertSame('left', $transitions->apply('employee', $dora->id, 'state', 'leave')->get('state'));
    }

    public function testTheDefaultLabelIsNeverARestrictedField(): void
    {
        $this->metadata()->createObject('note', 'Note', 'Notes');
        $this->metadata()->createField('note', 'secret', 'text', 'Secret');
        $this->metadata()->createField('note', 'title', 'text', 'Title');
        self::assertSame('secret', $this->labelField('note'));

        $this->metadata()->restrictField('note', 'secret', FieldRestriction::Read);

        self::assertSame('title', $this->labelField('note'));
    }

    /**
     * @phpstan-impure the label field changes with the restrictions
     */
    private function labelField(string $object): ?string
    {
        return self::getContainer()->get(RecordLabels::class)->fieldFor($this->registry()->getObject($object))?->name;
    }

    private function employee(string $name): RecordOutput
    {
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each('employee') as $record) {
            if ($record->get('name') === $name) {
                return $record;
            }
        }
        self::fail(\sprintf('No employee "%s".', $name));
    }

    /**
     * @param list<FilterCriterion> $criteria
     *
     * @return list<array<string, mixed>>
     */
    private function grid(string $object, array $criteria = [], string $sort = 'name'): array
    {
        $query = new GridQuery(source: ['object' => $object], criteria: $criteria, sort: [new SortOrder($sort, SortDirection::Asc)]);

        return array_values([...self::getContainer()->get(RecordGridSourceInterface::class)->fetch($query)]);
    }

    private function assertGridRefused(callable $query): void
    {
        try {
            $query();
            self::fail('The query was not refused.');
        } catch (\InvalidArgumentException|InvalidRecordSearch $e) {
            // The grid's source refuses it as a wrong query, the finder as a search that cannot run.
            self::assertStringContainsString('cannot be read', $e->getMessage());
        }
    }

    /**
     * @param list<string> $items
     */
    private function signInWith(array $items): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('bruno@example.com', 'correct horse battery staple', 'Bruno', 'Munari');
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach ($items as $item) {
            $this->rbac()->assign('bruno@example.com', $item);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('bruno@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /**
     * @return array{bool, bool} whether the field's read and write permissions exist
     */
    private function fieldPermissions(string $object, string $field): array
    {
        $items = self::getContainer()->get(ItemStorageInterface::class);

        return [
            null !== $items->getItem(Permissions::field($object, $field, FieldAction::Read)),
            null !== $items->getItem(Permissions::field($object, $field, FieldAction::Write)),
        ];
    }

    /**
     * @param \Closure(): mixed $change
     */
    private function refusal(\Closure $change): string
    {
        try {
            $change();
        } catch (MetadataException $e) {
            return self::getContainer()->get(MessageTranslator::class)->trans($e->text(), 'en');
        }

        return '';
    }

    /**
     * @param \Closure(): mixed $write
     *
     * @return array<string, list<string>>
     */
    private function writeErrors(\Closure $write): array
    {
        try {
            $write();
        } catch (RecordValidationFailed $e) {
            return $this->translated($e->errors);
        }

        return [];
    }

    /**
     * @param array<string, list<string|Message>> $errors
     *
     * @return array<string, list<string>>
     */
    private function translated(array $errors): array
    {
        $translator = self::getContainer()->get(MessageTranslator::class);

        return array_map(static fn (array $messages): array => array_map(static fn (string|Message $message): string => \is_string($message) ? $message : $translator->trans($message, 'en'), $messages), $errors);
    }

    private function metadata(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }

    private function records(): RecordManagerInterface
    {
        return self::getContainer()->get(RecordManagerInterface::class);
    }

    private function rbac(): RbacManagerInterface
    {
        return self::getContainer()->get(RbacManagerInterface::class);
    }
}
