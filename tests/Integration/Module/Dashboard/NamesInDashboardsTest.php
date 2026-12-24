<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Dashboard;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Application\DashboardYaml;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Tests\Support\CreatesPetObject;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The lifecycle of what the dashboards name: archiving refused, renames carried into them.
 */
final class NamesInDashboardsTest extends KernelTestCase
{
    use CreatesPetObject;

    private const string PETS = <<<'YAML'
        # The pets of the clinic.
        label: Pets
        roles: [ROLE_VET, ROLE_CLERK]
        tiles:
          - { type: number, label: Heaviest, object: pet, value: max.weight, filters: [{ field: born_on, operator: lt, value: 2026-01-01 }] }
          - { type: table, label: By species, object: pet, group_by: species, values: [count, avg.weight], sort: -avg.weight }
          - { type: records, label: Latest, object: pet, fields: [name, weight], sort: -weight }
        YAML;

    private DashboardAdministration $dashboards;
    private MetadataManagerInterface $metadata;
    private WorkspaceRolesInterface $roles;

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createPetObject($container);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $this->roles = $container->get(WorkspaceRolesInterface::class);
        $this->roles->createRole('ROLE_VET', null, []);
        $this->roles->createRole('ROLE_CLERK', null, []);
        $this->metadata = $container->get(MetadataManagerInterface::class);
        $this->dashboards = $container->get(DashboardAdministration::class);
        $this->dashboards->create('pets', self::PETS);
    }

    public function testArchivingWhatADashboardShowsIsRefused(): void
    {
        foreach ([[null, 'dashboard "pets" (Heaviest, By species, Latest)'], ['weight', 'dashboard "pets" (Heaviest, By species, Latest)'], ['species', 'dashboard "pets" (By species)'], ['born_on', 'dashboard "pets" (Heaviest)']] as [$field, $use]) {
            try {
                null === $field ? $this->metadata->archiveObject('pet') : $this->metadata->archiveField('pet', $field);
                self::fail('Refused.');
            } catch (MetadataException $e) {
                self::assertStringContainsString($use, $e->getMessage());
            }
        }
        // Not shown: archived, and the dashboard is as it was written.
        $this->metadata->archiveField('pet', 'age');
        self::assertSame(self::PETS, $this->dashboards->find('pets')?->source);
    }

    public function testRenamesFollow(): void
    {
        $this->metadata->renameField('pet', 'weight', 'mass');
        $this->metadata->renameObject('pet', 'animal');
        $this->roles->renameRole('ROLE_VET', 'ROLE_DOCTOR');

        self::assertSame([
            'label' => 'Pets',
            'roles' => ['ROLE_DOCTOR', 'ROLE_CLERK'],
            'tiles' => [
                ['type' => 'number', 'label' => 'Heaviest', 'object' => 'animal', 'value' => 'max.mass', 'filters' => [['field' => 'born_on', 'operator' => 'lt', 'value' => '2026-01-01']]],
                ['type' => 'table', 'label' => 'By species', 'object' => 'animal', 'group_by' => 'species', 'values' => ['count', 'avg.mass'], 'sort' => '-avg.mass'],
                ['type' => 'records', 'label' => 'Latest', 'object' => 'animal', 'fields' => ['name', 'mass'], 'sort' => '-mass'],
            ],
        ], $this->data());
        // Still one that can be saved.
        $dashboard = $this->dashboards->find('pets');
        self::assertNotNull($dashboard);
        $this->dashboards->update($dashboard, $dashboard->source);
    }

    public function testNamesThroughARelationAndOfTheFiltersFollow(): void
    {
        $this->metadata->createObject('owner', 'Owner', 'Owners');
        $this->metadata->createField('owner', 'city', 'text', 'City');
        $this->metadata->createField('owner', 'friend', 'relation', 'Friend', settings: ['target' => 'owner']);
        $this->metadata->createField('pet', 'keeper', 'relation', 'Keeper', settings: ['target' => 'owner']);
        $this->dashboards->create('owners', <<<'YAML'
            label: Owners
            filters:
              - { name: keeper, type: record, object: owner, label: Keeper, fields: { pet: keeper, owner: friend.friend } }
            tiles:
              - { type: bar, label: By city, object: pet, group_by: keeper.city, filters: [{ field: keeper.city, operator: not_empty }] }
            YAML);
        foreach ([['owner', 'city', 'By city'], ['pet', 'keeper', 'Keeper, By city'], ['owner', 'friend', 'Keeper']] as [$object, $field, $uses]) {
            try {
                $this->metadata->archiveField($object, $field);
                self::fail('Refused.');
            } catch (MetadataException $e) {
                self::assertStringContainsString('dashboard "owners" ('.$uses.')', $e->getMessage());
            }
        }

        $this->metadata->renameField('owner', 'city', 'town');
        $this->metadata->renameField('owner', 'friend', 'mate');
        $this->metadata->renameField('pet', 'keeper', 'holder');
        $this->metadata->renameObject('owner', 'person');
        $dashboard = $this->dashboards->find('owners');
        self::assertNotNull($dashboard);
        self::assertSame([
            'label' => 'Owners',
            'filters' => [['name' => 'keeper', 'type' => 'record', 'object' => 'person', 'label' => 'Keeper', 'fields' => ['pet' => 'holder', 'person' => 'mate.mate']]],
            'tiles' => [['type' => 'bar', 'label' => 'By city', 'object' => 'pet', 'group_by' => 'holder.town', 'filters' => [['field' => 'holder.town', 'operator' => 'not_empty']]]],
        ], DashboardYaml::parse($dashboard->source));
        $this->dashboards->update($dashboard, $dashboard->source);
    }

    public function testADeletedRoleNeverOpensTheDashboardToEveryone(): void
    {
        $this->roles->deleteRole('ROLE_VET');
        $this->roles->deleteRole('ROLE_CLERK');
        self::assertSame(['ROLE_VET', 'ROLE_CLERK'], DashboardYaml::definition($this->dashboards->find('pets')->source ?? '')->roles);
    }

    private function data(): mixed
    {
        return DashboardYaml::parse($this->dashboards->find('pets')->source ?? '');
    }
}
