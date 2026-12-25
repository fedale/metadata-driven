<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Uninstall\LockTimeout;
use App\Module\Package\Application\Uninstall\PackageUninstaller;
use App\Module\Package\Application\Uninstall\UninstalledObject;
use App\Module\Package\Domain\Exception\UninstallRefused;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Module\Package\Infrastructure\Dbal\DbalLockTimeout;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use App\Shared\Infrastructure\Session\SessionHandlerFactory;
use App\Tests\Support\ExamplePackage;
use Doctrine\DBAL\Connection;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;

/**
 * Uninstalls packages through the real metadata API, against the real database: the example
 * package with one item of every kind, its objects pointing at each other (package()).
 */
final class PackageUninstallerTest extends KernelTestCase
{
    /** What an install and its uninstall leave: what happened, and the bytes metadata:files:gc deletes. */
    private const array LEFT = ['core.file', 'core.schema_change_log', 'core.metadata_revision', 'core.workflow_usage'];

    private const array WAITING = [
        'trigger' => ['on' => 'created', 'object' => 'acme.tag', 'when' => 'after'],
        'steps' => [
            ['key' => 'later', 'type' => 'wait', 'for' => '2 days'],
            ['key' => 'more', 'type' => 'update_record', 'object' => 'acme.tag', 'id' => '{{ $trigger.record.id }}', 'values' => ['name' => 'old']],
        ],
    ];

    private const array NAMING = [
        'trigger' => ['on' => 'called', 'input' => [['name' => 'sku', 'type' => 'text', 'required' => true]]],
        'steps' => [['key' => 'back', 'type' => 'return', 'values' => ['tag' => 'restock {{ $trigger.input.sku }}']]],
    ];

    public function testLeavesNothingOfThePackageBehind(): void
    {
        $before = $this->rows();
        $this->install();
        self::assertNotSame($before, $this->rows());

        $report = $this->uninstaller()->uninstall('acme/shop');

        self::assertSame($before, $this->rows());
        self::assertSame(['1.0.0', ['category', 'product', 'shelf', 'tag'], 6, 0], [$report->version, array_map(static fn (UninstalledObject $object): string => $object->name, $report->objects), $report->records(), $report->userRecords()]);
        self::assertSame([['catalogue'], ['overview'], ['shop'], ['ROLE_SHOP_VIEWER' => []], []], [$report->forms, $report->dashboards, $report->sections, $report->roles, $report->keptRoles]);
        self::assertEqualsCanonicalizing(['Later', 'Tag name'], $report->workflows);
    }

    public function testInstalledAgainItIsAsTheFirstTime(): void
    {
        $this->install();
        $first = $this->rows();
        $this->uninstaller()->uninstall('acme/shop');

        $this->install();

        self::assertSame($first, $this->rows());
        self::assertCount(2, iterator_to_array(self::getContainer()->get(RecordFinderInterface::class)->each('product'), false));
    }

    public function testThePreviewTellsWhatIsTheUsersAndChangesNothing(): void
    {
        $this->install();
        $metadata = $this->metadata();
        $metadata->createField('product', 'colour', 'text', 'Colour');
        $metadata->renameField('product', 'name', 'title');
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->create(new RecordInput('tag', ['name' => 'mine']));
        $chair = $this->record('product', 'sku', 'OSL-01');
        $records->update($chair->id, new RecordInput('product', ['title' => 'Oslo armchair'] + $chair->values));
        $this->createUser('ada@example.com');
        $this->roles()->setRoles('ada@example.com', ['ROLE_SHOP_VIEWER']);
        $this->addPersonalDashboard('ada@example.com', 'product');
        $this->addPersonalDashboard('ada@example.com', 'account');
        $before = $this->rows();

        $preview = $this->uninstaller()->preview('acme/shop');

        self::assertSame([
            'category' => [2, 0, []],
            'product' => [2, 1, ['colour']],
            'shelf' => [0, 0, []],
            'tag' => [3, 1, []],
        ], array_combine(
            array_map(static fn (UninstalledObject $object): string => $object->name, $preview->objects),
            array_map(static fn (UninstalledObject $object): array => [$object->records, $object->userRecords(), $object->ownFields], $preview->objects),
        ));
        self::assertSame(['ROLE_SHOP_VIEWER' => ['ada@example.com']], $preview->roles);
        self::assertSame([1, []], [$preview->personalDashboards, $preview->refusals]);
        self::assertSame($before, $this->rows());
        self::assertTrue($this->registry()->hasObject('product'));

        // What the preview said, and nothing in the way: the user's field, records and assignment go.
        $this->uninstaller()->uninstall('acme/shop');
        self::assertFalse($this->registry()->hasObject('product'));
        self::assertSame([], $this->roles()->rolesOf('ada@example.com'));
        self::assertCount(2, self::getContainer()->get(PersonalDashboardRepository::class)->ownedBy('ada@example.com'));
    }

    public function testAnObjectArchivedHereGoesToo(): void
    {
        $this->install();
        $this->metadata()->archiveField('product', 'tags');
        $this->workflowManager()->delete(self::getContainer()->get(WorkflowRepository::class)->findByName('Later') ?? self::fail());
        $this->metadata()->archiveObject('tag');

        $report = $this->uninstaller()->uninstall('acme/shop');

        self::assertSame([null], array_values(array_map(static fn (UninstalledObject $object): ?int => $object->records, array_filter($report->objects, static fn (UninstalledObject $object): bool => 'tag' === $object->name))));
        self::assertSame([[], []], [$this->registry()->allObjects(), $this->registry()->archivedObjects()]);
    }

    /**
     * Everything of the workspace using what would go, told at once.
     */
    public function testRefusedWhileWhatStaysUsesItsObjects(): void
    {
        $this->install();
        $metadata = $this->metadata();
        $metadata->createObject('review', 'Review', 'Reviews');
        $metadata->createField('review', 'product', 'relation', 'Product', settings: ['target' => 'product']);
        $metadata->createField('review', 'tag', 'relation', 'Tag', settings: ['target' => 'tag']);
        $metadata->archiveField('review', 'tag');
        $metadata->saveForm('mine', "label: Mine\nobject: product\n");
        self::getContainer()->get(WorkspaceDashboardsInterface::class)->create('reviews', ['label' => 'Reviews', 'tiles' => [['type' => 'number', 'label' => 'Products', 'object' => 'product']]]);
        $before = $this->rows();

        $expected = [
            'Its object "product" is used by what would stay: relation field "review.product" points at it, form "mine" ((root)), dashboard "reviews" (Products).',
            'Its object "tag" is used by what would stay: relation field "review.tag" (archived) points at it.',
        ];
        self::assertSame($expected, $this->refusals('acme/shop'));
        self::assertSame($expected, array_map(strval(...), $this->uninstaller()->preview('acme/shop')->refusals));
        self::assertSame($before, $this->rows());

        // Without them, the user's object stays.
        $metadata = $this->metadata();
        $metadata->purgeField('review', 'tag');
        $metadata->archiveField('review', 'product');
        $metadata->purgeField('review', 'product');
        $metadata->deleteForm('mine');
        $dashboards = self::getContainer()->get(WorkspaceDashboardsInterface::class);
        $dashboards->delete((string) array_find_key($dashboards->all(), static fn ($dashboard): bool => 'reviews' === $dashboard->name));
        $this->uninstaller()->uninstall('acme/shop');
        self::assertSame(['review'], array_keys($this->registry()->allObjects()));
    }

    public function testRefusedWhileAnotherPackageRequiresIt(): void
    {
        $installer = self::getContainer()->get(PackageInstaller::class);
        $installer->install(ExamplePackage::places(), ExamplePackage::PLACES);
        $installer->install(ExamplePackage::people(), ExamplePackage::PEOPLE);

        self::assertContains('acme/people requires it: uninstall that one first.', $this->refusals('acme/places'));

        self::assertSame(['acme/places'], $this->uninstaller()->uninstall('acme/people')->unneededPackages);
        self::assertTrue($this->registry()->hasObject('region'));
        self::assertSame([], $this->uninstaller()->uninstall('acme/places')->unneededPackages);
        self::assertSame([], $this->registry()->allObjects());
    }

    public function testRefusedWhileOneOfItsWorkflowsHasARunWaiting(): void
    {
        $this->install();
        $this->signInAsSuperAdmin();
        $workflow = self::getContainer()->get(WorkflowRepository::class)->findByName('Later') ?? self::fail();
        $this->workflowManager()->activate($workflow);
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('tag', ['name' => 'mine']));
        $run = self::getContainer()->get(Connection::class)->fetchOne("SELECT id FROM core.workflow_run WHERE status = 'waiting'");
        self::assertIsString($run);

        self::assertSame([\sprintf('Its workflow "Later" has runs waiting to be resumed: %s. Wait for them, or delete the workflow with them first.', $run)], $this->refusals('acme/shop'));

        $this->workflowManager()->delete(self::getContainer()->get(WorkflowRepository::class)->findByName('Later') ?? self::fail());
        $this->uninstaller()->uninstall('acme/shop');
        self::assertFalse($this->registry()->hasObject('tag'));
    }

    public function testRefusedWhileAnActiveWorkflowCallsOneOfIts(): void
    {
        $this->install();
        $this->signInAsSuperAdmin();
        $this->metadata()->createObject('review', 'Review', 'Reviews');
        $this->metadata()->createField('review', 'title', 'text', 'Title');
        $this->workflowManager()->activate(self::getContainer()->get(WorkflowRepository::class)->findByName('Tag name') ?? self::fail());
        $mine = $this->workflowManager()->create('Mine', null, "trigger: { on: created, object: review, when: after }\nsteps: [{ key: a, type: run_workflow, workflow: 'Tag name', input: { sku: x } }]");
        self::assertSame([], $this->uninstaller()->preview('acme/shop')->refusals);
        $this->workflowManager()->activate(self::getContainer()->get(WorkflowRepository::class)->find($mine->getId()) ?? self::fail());

        self::assertSame(['Its workflow "Tag name" is called by the active workflow "Mine", which would stay.'], $this->refusals('acme/shop'));
    }

    public function testARoleChangedHereIsLeftToTheWorkspace(): void
    {
        $this->install();
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        $this->roles()->setPermissions('ROLE_SHOP_VIEWER', [...$this->roles()->permissionsOf('ROLE_SHOP_VIEWER'), Permissions::ROLES]);

        $report = $this->uninstaller()->uninstall('acme/shop');

        self::assertSame([[], ['ROLE_SHOP_VIEWER']], [$report->roles, $report->keptRoles]);
        self::assertSame([Permissions::ROLES], $this->roles()->permissionsOf('ROLE_SHOP_VIEWER'));
    }

    /**
     * An export under the package's name records the user's own items too: they are not the package's.
     */
    public function testAnItemOnlyExportedStays(): void
    {
        $this->install();
        $this->metadata()->createObject('review', 'Review', 'Reviews');
        $this->metadata()->createField('review', 'title', 'text', 'Title');
        self::getContainer()->get(PackageExporter::class)->export(new ExportPackageCommand('acme/shop', '1.1.0', ['category', 'product', 'review', 'shelf', 'tag'], ['catalogue']));

        $this->uninstaller()->uninstall('acme/shop');

        self::assertSame(['review'], array_keys($this->registry()->allObjects()));
        self::assertSame([], self::getContainer()->get(PackageItemRepository::class)->itemsOf('acme/shop'));
    }

    public function testATextTheWorkspacePlacesElsewhereStays(): void
    {
        $this->install();
        $this->metadata()->createObject('review', 'Review', 'Reviews');
        $this->metadata()->createField('review', 'title', 'text', 'Title');
        $this->metadata()->saveForm('mine', "label: Mine\nobject: review\nlayout: '<p>{t:identity}</p>{title}'\n");

        $this->uninstaller()->uninstall('acme/shop');

        self::assertSame(['identity'], array_column(self::getContainer()->get(MetadataTranslationsInterface::class)->texts(), 'name'));
    }

    public function testAFailureHalfwayLeavesEverything(): void
    {
        $this->install();
        $before = $this->rows();
        // A table of someone else's on the package's: PostgreSQL refuses to drop it, last of all.
        $connection = self::getContainer()->get(Connection::class);
        $table = $this->registry()->getObject('tag')->tableName;
        $connection->executeStatement(\sprintf('CREATE TABLE by_hand (tag_id UUID REFERENCES %s (id))', $connection->quoteSingleIdentifier($table)));

        try {
            $this->uninstaller()->uninstall('acme/shop');
            self::fail('PostgreSQL refuses to drop the table.');
        } catch (\Doctrine\DBAL\Exception\DriverException) {
        }

        $connection->executeStatement('DROP TABLE by_hand');
        self::assertSame($before, $this->rows());
        self::assertTrue($this->registry()->hasObject('tag'));
        self::assertNotNull(self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/shop'));
        self::assertCount(1, self::getContainer()->get(WorkspaceNavigationInterface::class)->sections());
    }

    /**
     * Another connection holds what the uninstall needs: it gives up rather than wait on.
     */
    public function testGivesUpWhenSomethingElseHoldsWhatItNeeds(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::getContainer()->set(LockTimeout::class, new DbalLockTimeout($connection, 100));
        $uninstaller = $this->uninstaller();
        [$dsn, $user, $password] = self::getContainer()->get(SessionHandlerFactory::class)->postgresConnection();
        $other = new \PDO($dsn, $user, $password);
        $other->beginTransaction();
        try {
            $other->exec('LOCK TABLE core.package_installation IN ACCESS EXCLUSIVE MODE');
            $uninstaller->uninstall('acme/shop');
            self::fail('The table is locked.');
        } catch (UninstallRefused $e) {
            self::assertStringContainsString('Something else is using what it would delete', $e->getMessage());
        } finally {
            $other->rollBack();
        }
    }

    public function testAPackageNotInstalledIsRefused(): void
    {
        self::assertSame(['acme/shop is not installed.'], $this->refusals('acme/shop'));
    }

    public function testTheCommandAsksForTheNameBack(): void
    {
        $this->install();

        $tester = $this->command();
        self::assertSame(0, $tester->execute(['package' => 'acme/shop', '--dry-run' => true]));
        self::assertStringContainsString('acme/shop 1.0.0 can be uninstalled. Dry run: nothing was changed.', $tester->getDisplay());

        self::assertSame(1, $tester->execute(['package' => 'acme/shop'], ['interactive' => false]));
        self::assertStringContainsString('Not confirmed: nothing was uninstalled.', $tester->getDisplay());
        $tester->setInputs(['acme/shoe']);
        self::assertSame(1, $tester->execute(['package' => 'acme/shop']));
        self::assertTrue($this->registry()->hasObject('product'));

        self::assertSame(0, $tester->execute(['package' => 'acme/shop', '--confirm' => 'acme/shop'], ['interactive' => false]));
        self::assertStringContainsString('acme/shop 1.0.0 uninstalled, with 6 record(s).', $tester->getDisplay());
        self::assertFalse($this->registry()->hasObject('product'));

        self::assertSame(1, $tester->execute(['package' => 'acme/shop']));
        self::assertStringContainsString('acme/shop is not installed.', $tester->getDisplay());
    }

    public function testTheCommandListsWhatPreventsIt(): void
    {
        $this->install();
        $this->metadata()->saveForm('mine', "label: Mine\nobject: product\n");

        $tester = $this->command();

        self::assertSame(1, $tester->execute(['package' => 'acme/shop', '--dry-run' => true]));
        self::assertStringContainsString('form "mine"', $tester->getDisplay());
    }

    /**
     * The example package with a workflow that waits, one that is called, a role, a dashboard and a
     * section; category and a new object, shelf, point at each other, and a rollup of category reads
     * product, which points at it.
     */
    private function package(): Package
    {
        $fixture = ExamplePackage::package();
        $documents = array_map(static function (Document $document): Document {
            if ('objects/category.yaml' !== $document->path) {
                return $document;
            }
            self::assertIsArray($document->spec['fields']);
            $fields = [
                ...$document->spec['fields'],
                ['id' => 'acme.category.main_shelf', 'name' => 'main_shelf', 'type' => 'relation', 'label' => 'Main shelf', 'settings' => ['target' => 'acme.shelf']],
                ['id' => 'acme.category.seats', 'name' => 'seats', 'type' => 'rollup', 'label' => 'Seats', 'settings' => ['source' => 'product.category', 'function' => 'sum', 'field' => 'seats']],
            ];

            return new Document($document->kind, $document->id, ['fields' => $fields] + $document->spec, $document->path);
        }, $fixture->documents);
        $spec = $fixture->manifest->spec;
        $spec['resources'] = [...(\is_array($spec['resources'] ?? null) ? $spec['resources'] : []), 'workflows/*.yaml', 'roles/*.yaml', 'dashboards/*.yaml', 'navigation/*.yaml'];

        return new Package(new Document($fixture->manifest->kind, $fixture->manifest->id, $spec, $fixture->manifest->path), [
            ...$documents,
            new Document(DocumentKind::Object, 'acme.shelf', ['name' => 'shelf', 'label' => 'Shelf', 'plural' => 'Shelves', 'fields' => [
                ['id' => 'acme.shelf.code', 'name' => 'code', 'type' => 'text', 'label' => 'Code'],
                ['id' => 'acme.shelf.category', 'name' => 'category', 'type' => 'relation', 'label' => 'Category', 'settings' => ['target' => 'acme.category']],
                ['id' => 'acme.shelf.others', 'name' => 'others', 'type' => 'many_to_many', 'label' => 'Others', 'settings' => ['target' => 'acme.category']],
            ]], 'objects/shelf.yaml'),
            new Document(DocumentKind::Workflow, 'acme.workflow.later', ['name' => 'Later', 'definition' => self::WAITING], 'workflows/later.yaml'),
            new Document(DocumentKind::Workflow, 'acme.workflow.tag_name', ['name' => 'Tag name', 'definition' => self::NAMING], 'workflows/tag_name.yaml'),
            new Document(DocumentKind::Role, 'acme.role.viewer', ['name' => 'ROLE_SHOP_VIEWER', 'label' => 'Shop viewer', 'records' => [['object' => 'acme.product', 'actions' => ['read']]]], 'roles/shop_viewer.yaml'),
            new Document(DocumentKind::Dashboard, 'acme.dashboard.overview', ['name' => 'overview', 'definition' => ['label' => 'Overview', 'roles' => ['acme.role.viewer'], 'tiles' => [['type' => 'number', 'label' => 'Products', 'object' => 'acme.product']]]], 'dashboards/overview.yaml'),
            new Document(DocumentKind::Navigation, 'acme.navigation', ['sections' => [['id' => 'acme.navigation.shop', 'name' => 'shop', 'label' => 'Shop', 'items' => [['object' => 'acme.product'], ['dashboard' => 'acme.dashboard.overview'], ['form' => 'acme.catalogue']]]], 'hidden' => ['acme.tag']], 'navigation/shop.yaml'),
        ], $fixture->directory);
    }

    private function install(): void
    {
        self::getContainer()->get(PackageInstaller::class)->install($this->package(), ExamplePackage::DIRECTORY);
    }

    /**
     * Every table of the application and of the workspace, with its number of rows.
     *
     * @return array<string, int>
     */
    private function rows(): array
    {
        $connection = self::getContainer()->get(Connection::class);
        $rows = [];
        $tables = $connection->fetchFirstColumn("SELECT quote_ident(table_schema) || '.' || quote_ident(table_name) FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND table_schema NOT IN ('pg_catalog', 'information_schema') ORDER BY 1");
        foreach ($tables as $table) {
            self::assertIsString($table);
            if (!\in_array($table, self::LEFT, true)) {
                $count = $connection->fetchOne('SELECT COUNT(*) FROM '.$table);
                self::assertIsInt($count);
                $rows[$table] = $count;
            }
        }

        return $rows;
    }

    /**
     * @return list<string> why it cannot be uninstalled
     */
    private function refusals(string $package): array
    {
        try {
            $this->uninstaller()->uninstall($package);
        } catch (UninstallRefused $e) {
            return array_map(strval(...), $e->reasons);
        }
        self::fail(\sprintf('%s can be uninstalled.', $package));
    }

    private function record(string $object, string $field, string $value): RecordOutput
    {
        return self::getContainer()->get(RecordFinderInterface::class)->findBy($object, $field, $value) ?? self::fail(\sprintf('No %s %s.', $object, $value));
    }

    private function addPersonalDashboard(string $email, string $object): void
    {
        $now = new \DateTimeImmutable();
        self::getContainer()->get(PersonalDashboardRepository::class)->add($email, Dashboard::personal(Uuid::v7()->toRfc4122(), "label: Mine\ntiles:\n  - { type: number, label: All, object: $object }\n", $now, $now));
    }

    private function createUser(string $email): void
    {
        self::getContainer()->get(UserManagerInterface::class)->createUser($email, 'correct horse battery staple', 'Ada', 'Lovelace');
    }

    /**
     * Activating needs someone signed in: whose permissions the steps use.
     */
    private function signInAsSuperAdmin(): void
    {
        $container = self::getContainer();
        $this->createUser('admin@example.com');
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(RbacManagerInterface::class)->assign('admin@example.com', Permissions::SUPER_ADMIN_ROLE);
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('admin@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function command(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('metadata:package:uninstall'));
    }

    private function uninstaller(): PackageUninstaller
    {
        return self::getContainer()->get(PackageUninstaller::class);
    }

    private function metadata(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }

    private function workflowManager(): WorkflowManager
    {
        return self::getContainer()->get(WorkflowManager::class);
    }
}
