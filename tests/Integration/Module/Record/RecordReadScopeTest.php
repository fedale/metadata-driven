<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGroup;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordLabel;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordCounterInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordLookupInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\CreatesRelatedObjects;
use Fedale\GridviewBundle\DataSource\GridQuery;
use Fedale\GridviewBundle\DataSource\SortDirection;
use Fedale\GridviewBundle\DataSource\SortOrder;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The read policies applied (phase 4 of docs/internal/conditional-permissions-plan.md): a role
 * seeing only the people of Rome, and the pets whose name starts with R, reads nothing else
 * through any read path; a row out of its scope is as good as deleted, and a related record out
 * of it is named by its id.
 */
final class RecordReadScopeTest extends KernelTestCase
{
    use CreatesRelatedObjects;

    private string $ada;

    private string $bruno;

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createRelatedObjects($container);
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('person', 'pet_count', 'rollup', 'Pets', settings: ['source' => 'pet.owner', 'function' => 'count']));
        $records = $this->records();
        $this->ada = $records->create(new RecordInput('person', ['full_name' => 'Ada Lovelace', 'city' => 'Rome']))->id;
        $this->bruno = $records->create(new RecordInput('person', ['full_name' => 'Bruno Munari', 'city' => 'Milan', 'manager' => $this->ada]))->id;
        $records->update($this->ada, new RecordInput('person', ['manager' => $this->bruno]));
        $records->create(new RecordInput('pet', ['name' => 'Rex', 'owner' => $this->ada]));
        $records->create(new RecordInput('pet', ['name' => 'Fido', 'owner' => $this->ada]));
        $records->create(new RecordInput('pet', ['name' => 'Rocky', 'owner' => $this->bruno]));

        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_ROME', null, []);
        $policies = $container->get(RecordPoliciesInterface::class);
        $policies->save(new RecordPolicy('ROLE_ROME', 'person', RecordAction::Read, RuleJson::decodeString('{"field":"city","op":"eq","value":"Rome"}'), ['full_name', 'city', 'pet_count']));
        $policies->save(new RecordPolicy('ROLE_ROME', 'pet', RecordAction::Read, RuleJson::decodeString('{"field":"name","op":"starts_with","value":"R"}')));
    }

    public function testGridsAndCountsListTheRowsInScope(): void
    {
        $this->signInWith('ROLE_ROME');

        self::assertSame(['Ada Lovelace'], array_column($this->rows('person', 'full_name'), 'full_name'));
        self::assertSame(1, self::getContainer()->get(RecordGridSourceInterface::class)->count(new GridQuery(source: ['object' => 'person'])));
        self::assertSame(1, self::getContainer()->get(RecordCounterInterface::class)->count('person'));
        self::assertSame(['Rex', 'Rocky'], array_column($this->rows('pet', 'name'), 'name'));
    }

    public function testFieldsOutOfTheListAreNotRead(): void
    {
        $this->signInWith('ROLE_ROME');

        $row = $this->rows('person', 'full_name')[0];
        self::assertArrayNotHasKey('manager', $row);
        self::assertArrayNotHasKey('manager', $this->finder()->find('person', $this->ada)->values ?? []);
        self::assertFalse($this->fields()->canRead($this->object('person'), $this->object('person')->field('manager')));
    }

    public function testARelatedRecordOutOfScopeIsNamedByItsIdAndCountsForNothing(): void
    {
        $this->signInWith('ROLE_ROME');

        $pets = array_column($this->rows('pet', 'name'), null, 'name');
        self::assertSame('Ada Lovelace', $pets['Rex']['owner__label'] ?? null);
        self::assertArrayHasKey('owner__label', $pets['Rocky']);
        self::assertNull($pets['Rocky']['owner__label'], 'Bruno is out of scope: named by his id.');
        self::assertSame($this->bruno, $pets['Rocky']['owner'] ?? null);
        // The search doesn't match a label the reader may not see.
        self::assertSame([], $this->rows('pet', 'name', 'munari', ['owner']));
        // Fido, out of scope, isn't counted by Ada's rollup.
        self::assertSame(1, $this->finder()->find('person', $this->ada)?->get('pet_count'));
    }

    public function testFindingAndSearchingSkipTheRowsOutOfScope(): void
    {
        $this->signInWith('ROLE_ROME');

        self::assertNull($this->finder()->find('person', $this->bruno));
        self::assertNotNull($this->finder()->find('person', $this->ada));
        self::assertNull($this->finder()->findBy('person', 'full_name', 'Bruno Munari'));
        $found = $this->finder()->search('person', []);
        self::assertSame(1, $found->total);
        self::assertSame([$this->ada], array_map(static fn (RecordOutput $record): string => $record->id, $found->records));
        $counted = $this->finder()->aggregate('person', [], grouping: new RecordGrouping('city'));
        self::assertSame([1, ['Rome']], [$counted->total->count, array_map(static fn (RecordGroup $group): mixed => $group->value, $counted->groups)]);
        self::assertSame(['Rex'], array_map(static fn (RecordOutput $pet): mixed => $pet->get('name'), $this->finder()->findReferencing('pet', 'owner', $this->ada)));
        self::assertSame([1], array_map(static fn ($group): int => $group->total, $this->finder()->referencing('person', $this->ada)), 'One pet of Ada in scope.');
    }

    public function testAFieldOfARelatedRecordOutOfScopeHasNoValue(): void
    {
        $this->signInWith('ROLE_ROME');

        $byCity = $this->finder()->aggregate('pet', [], grouping: new RecordGrouping('city', via: 'owner', sort: RecordGrouping::BY_GROUP, descending: false));
        self::assertSame([['Rome', 1], [null, 1]], array_map(static fn (RecordGroup $group): array => [$group->value, $group->count], $byCity->groups), 'Bruno, of Milan, is out of scope.');
        self::assertSame(0, $this->finder()->search('pet', [new RecordFilter('city', 'eq', 'Milan', 'owner')])->total);
        // The manager is not among the fields they may read of a person.
        $this->expectException(InvalidRecordSearch::class);
        $this->finder()->search('pet', [new RecordFilter('manager', 'not_empty', via: 'owner')]);
    }

    public function testPickersOfferAndLabelTheRowsInScope(): void
    {
        $this->signInWith('ROLE_ROME');

        $lookup = self::getContainer()->get(RecordLookupInterface::class);
        self::assertSame([$this->ada], array_map(static fn (RecordLabel $label): string => $label->id, $lookup->search('person', '')));
        self::assertSame([$this->ada => 'Ada Lovelace'], $lookup->labels('person', [$this->ada, $this->bruno]));
    }

    public function testARuleOnTheUserHoldsForEveryRowOrNone(): void
    {
        self::getContainer()->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_ROME', 'person', RecordAction::Read, RuleJson::decodeString('{"any":[{"field":"city","op":"eq","value":"Rome"},{"var":"CURRENT_USER.email","op":"eq","value":"bruno@example.com"}]}')));
        $this->signInWith('ROLE_ROME');

        self::assertCount(2, $this->rows('person', 'full_name'));
    }

    public function testAWorkflowActingAsTheRoleReadsItsScope(): void
    {
        $finder = $this->finder();

        self::assertNotNull($finder->find('person', $this->bruno), 'With no one signed in, every row.');
        self::assertNull($this->fields()->asRole('ROLE_ROME', fn (): ?RecordOutput => $finder->find('person', $this->bruno)));
        self::assertCount(2, $this->rows('person', 'full_name'));
    }

    private function signInWith(string $role): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('bruno@example.com', 'correct horse battery staple', 'Bruno', 'Munari');
        $container->get(RbacManagerInterface::class)->assign('bruno@example.com', $role);
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('bruno@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /**
     * @param list<string> $searchFields
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $object, string $sort, ?string $search = null, array $searchFields = []): array
    {
        $query = new GridQuery(source: ['object' => $object], sort: [new SortOrder($sort, SortDirection::Asc)], searchTerm: $search, searchFields: $searchFields);

        return array_values([...self::getContainer()->get(RecordGridSourceInterface::class)->fetch($query)]);
    }

    private function object(string $name): ObjectDefinitionDto
    {
        return self::getContainer()->get(MetadataRegistryInterface::class)->getObject($name);
    }

    private function records(): RecordManagerInterface
    {
        return self::getContainer()->get(RecordManagerInterface::class);
    }

    private function finder(): RecordFinderInterface
    {
        return self::getContainer()->get(RecordFinderInterface::class);
    }

    private function fields(): FieldAccessInterface
    {
        return self::getContainer()->get(FieldAccessInterface::class);
    }
}
