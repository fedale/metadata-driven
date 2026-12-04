<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\CreatesRelatedObjects;
use App\Tests\Support\CreatesTaggedContacts;
use Fedale\GridviewBundle\DataSource\GridQuery;
use Fedale\GridviewBundle\DataSource\SortDirection;
use Fedale\GridviewBundle\DataSource\SortOrder;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A related record's label is its own data: the grid shows it, and searches it, only to whom
 * may read its object (phase 0 of docs/internal/field-permissions-plan.md). Anyone else sees
 * the record named by its id, as a record without a label.
 */
final class RelatedLabelsAccessTest extends KernelTestCase
{
    use CreatesRelatedObjects;
    use CreatesTaggedContacts;

    private string $ada;

    private string $vip;

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createRelatedObjects($container);
        self::createTaggedContacts($container);
        $records = $container->get(RecordManagerInterface::class);
        $this->ada = $records->create(new RecordInput('person', ['full_name' => 'Ada Lovelace']))->id;
        $records->create(new RecordInput('pet', ['name' => 'Rex', 'owner' => $this->ada]));
        $this->vip = $records->create(new RecordInput('tag', ['name' => 'VIP']))->id;
        $records->create(new RecordInput('contact', ['full_name' => 'Anna', 'tags' => [$this->vip]]));
    }

    public function testWhoMayReadTheRelatedObjectSeesTheLabels(): void
    {
        $this->signInWith([Permissions::record('pet', RecordAction::Read), Permissions::record('person', RecordAction::Read), Permissions::record('contact', RecordAction::Read), Permissions::record('tag', RecordAction::Read)]);

        self::assertSame('Ada Lovelace', $this->rows('pet')[0]['owner__label'] ?? null);
        self::assertSame('VIP', $this->rows('contact')[0]['tags__label'] ?? null);
        self::assertCount(1, $this->rows('pet', 'lovelace', ['owner']));
        self::assertCount(1, $this->rows('contact', 'vip', ['tags']));
    }

    public function testAnyoneElseSeesTheRecordsByTheirIds(): void
    {
        $this->signInWith([Permissions::record('pet', RecordAction::Read), Permissions::record('contact', RecordAction::Read)]);

        $pet = $this->rows('pet')[0];
        self::assertNull($pet['owner__label'] ?? null, 'The grid names the owner by its id.');
        self::assertSame($this->ada, $pet['owner'] ?? null);
        self::assertSame(RecordLabels::fallback($this->vip), $this->rows('contact')[0]['tags__label'] ?? null);
        // A match would tell the labels.
        self::assertSame([], $this->rows('pet', 'lovelace', ['owner']));
        self::assertSame([], $this->rows('contact', 'vip', ['tags']));
    }

    public function testWithNoOneSignedInNothingIsChecked(): void
    {
        self::assertSame('Ada Lovelace', $this->rows('pet')[0]['owner__label'] ?? null);
    }

    /**
     * @param list<string> $permissions
     */
    private function signInWith(array $permissions): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('bruno@example.com', 'correct horse battery staple', 'Bruno', 'Munari');
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach ($permissions as $permission) {
            $container->get(RbacManagerInterface::class)->assign('bruno@example.com', $permission);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('bruno@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /**
     * @param list<string> $searchFields
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $object, ?string $search = null, array $searchFields = []): array
    {
        $field = 'pet' === $object ? 'name' : 'full_name';
        $query = new GridQuery(source: ['object' => $object], sort: [new SortOrder($field, SortDirection::Asc)], searchTerm: $search, searchFields: $searchFields);

        return array_values([...self::getContainer()->get(RecordGridSourceInterface::class)->fetch($query)]);
    }
}
