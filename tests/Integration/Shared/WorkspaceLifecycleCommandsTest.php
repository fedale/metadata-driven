<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\DashboardShareRepository;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceCreated;
use App\Shared\Workspace\WorkspaceSessions;
use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

/**
 * The workspace:* commands, phase 4 of the multi-tenancy plan.
 */
final class WorkspaceLifecycleCommandsTest extends KernelTestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    private ApplicationTester $console;
    private Connection $connection;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);
        $this->console = new ApplicationTester($application);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testAWorkspaceIsCreatedWithItsPermissionsAndItsFirstAdmin(): void
    {
        $this->command(['command' => 'workspace:create', 'slug' => 'globex', '--name' => 'Globex', '--admin-email' => 'Anna@Example.com', '--admin-password' => self::PASSWORD]);

        $globex = $this->workspace('globex');
        self::assertSame('Globex', $globex->name);
        self::assertNotFalse(
            $this->connection->fetchOne(\sprintf("SELECT 1 FROM %s.auth_item WHERE name = 'admin.metadata'", $globex->dataSchema)),
            'access:sync created the workspace\'s permissions.',
        );
        self::assertSame(
            ['ROLE_SUPER_ADMIN'],
            $this->connection->fetchFirstColumn(\sprintf("SELECT item_name FROM %s.auth_assignment WHERE user_id = 'anna@example.com'", $globex->dataSchema)),
        );
        self::assertSame(['anna@example.com'], $this->members($globex));
    }

    public function testAnExistingUserBecomesTheNewWorkspacesAdmin(): void
    {
        $this->command(['command' => 'user:create', 'email' => 'anna@example.com', '--password' => self::PASSWORD]);

        $this->command(['command' => 'workspace:create', 'slug' => 'globex', '--admin-email' => 'anna@example.com']);

        self::assertSame(['anna@example.com'], $this->members($this->workspace('globex')));
        self::assertSame(['anna@example.com'], $this->members($this->workspace('default')), 'Still a member where they were.');
    }

    public function testAWorkspaceIsSuspendedResumedAndListed(): void
    {
        $this->command(['command' => 'workspace:create', 'slug' => 'globex', '--name' => 'Globex']);

        $this->command(['command' => 'workspace:suspend', 'slug' => 'globex']);
        self::assertFalse($this->workspace('globex')->active);
        $this->command(['command' => 'workspace:list']);
        self::assertMatchesRegularExpression('/globex\s+Globex\s+suspended/', $this->console->getDisplay());

        $this->command(['command' => 'workspace:resume', 'slug' => 'globex']);
        self::assertTrue($this->workspace('globex')->active);
    }

    public function testAWorkspaceIsRenamedAndKeepsItsSlug(): void
    {
        $this->command(['command' => 'workspace:create', 'slug' => 'globex', '--name' => 'Globex']);

        $this->command(['command' => 'workspace:rename', 'slug' => 'globex', 'name' => '  Globex Corporation ']);
        self::assertSame('Globex Corporation', $this->workspace('globex')->name);

        self::assertSame(1, $this->console->run(['command' => 'workspace:rename', 'slug' => 'globex', 'name' => '  '], ['interactive' => false]));
        self::assertStringContainsString('1 to 255 characters', $this->console->getDisplay());
        self::assertSame('Globex Corporation', $this->workspace('globex')->name);
        self::assertSame(1, $this->console->run(['command' => 'workspace:rename', 'slug' => 'initech', 'name' => 'Initech'], ['interactive' => false]));
    }

    public function testAWorkspaceIsPutOnAPlan(): void
    {
        self::assertSame(1, $this->console->run(['command' => 'workspace:create', 'slug' => 'globex', '--plan' => 'gold'], ['interactive' => false]));
        self::assertStringContainsString('There is no plan "gold"', $this->console->getDisplay());
        self::assertNull(self::getContainer()->get(WorkspaceRegistry::class)->bySlug('globex'), 'Nothing created.');

        $this->command(['command' => 'workspace:create', 'slug' => 'globex', '--plan' => 'starter']);
        self::assertSame('starter', $this->workspace('globex')->plan);
        $this->command(['command' => 'workspace:plan', 'slug' => 'globex', 'plan' => 'business']);
        self::assertSame('business', $this->workspace('globex')->plan);
        $this->command(['command' => 'workspace:plan', 'slug' => 'default']);
        self::assertStringContainsString('default: unlimited (Unlimited), the default, no limit on workflow steps.', $this->console->getDisplay());
        $this->command(['command' => 'workspace:list']);
        self::assertMatchesRegularExpression('/globex\s+globex\s+active\s+business/', $this->console->getDisplay());
    }

    public function testAWorkspaceIsDeletedWithEverythingItHoldsOnceConfirmed(): void
    {
        $this->command(['command' => 'workspace:create', 'slug' => 'globex']);
        $this->command(['command' => 'metadata:object:create', 'name' => 'gadget', 'label-singular' => 'Gadget', 'label-plural' => 'Gadgets', '--workspace' => 'globex']);
        $globex = $this->workspace('globex');

        self::assertSame(1, $this->console->run(['command' => 'workspace:delete', 'slug' => 'globex'], ['interactive' => false]));
        self::assertStringContainsString('Not confirmed', $this->console->getDisplay());
        self::assertSame(1, $this->console->run(['command' => 'workspace:delete', 'slug' => 'default', '--confirm' => 'default'], ['interactive' => false]));
        self::assertStringContainsString('is the default workspace', $this->console->getDisplay());

        $this->command(['command' => 'workspace:delete', 'slug' => 'globex', '--confirm' => 'globex']);

        self::assertNull(self::getContainer()->get(WorkspaceRegistry::class)->bySlug('globex'));
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM core.metadata_object WHERE workspace_id = ?', [$globex->id]));
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM pg_namespace WHERE nspname = ?', [$globex->dataSchema]));
    }

    public function testAWorkspaceIsResetOnceConfirmedAndKeepsItsMembersAndSettings(): void
    {
        $this->command(['command' => 'workspace:create', 'slug' => 'globex', '--admin-email' => 'anna@example.com', '--admin-password' => self::PASSWORD]);
        $this->command(['command' => 'user:create', 'email' => 'bruno@example.com', '--password' => self::PASSWORD]);
        $this->command(['command' => 'workspace:member:add', 'workspace' => 'globex', 'email' => 'bruno@example.com']);
        $this->command(['command' => 'metadata:object:create', 'name' => 'gadget', 'label-singular' => 'Gadget', 'label-plural' => 'Gadgets', '--workspace' => 'globex']);
        $this->command(['command' => 'rbac:item:add', 'name' => 'ROLE_CLERK', '--type' => 'role', '--workspace' => 'globex']);
        $this->command(['command' => 'rbac:assign', 'user' => 'bruno@example.com', 'item' => 'ROLE_CLERK', '--workspace' => 'globex']);
        $this->command(['command' => 'api:key:create', 'name' => 'Shop sync', 'role' => 'ROLE_CLERK', '--workspace' => 'globex']);
        $this->command(['command' => 'preferences:set', 'preference' => 'theme', 'value' => 'dark', '--workspace' => 'globex']);
        $globex = $this->workspace('globex');
        self::getContainer()->get(WorkspaceSessions::class)->within($globex, static function (): void {
            self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('gadget', []));
            self::getContainer()->get(DashboardAdministration::class)->create('gadgets', "label: Gadgets\ntiles: [{ type: number, label: Gadgets, object: gadget }]");
            $now = new \DateTimeImmutable();
            $mine = Uuid::v7()->toRfc4122();
            self::getContainer()->get(PersonalDashboardRepository::class)->add('bruno@example.com', Dashboard::personal($mine, "label: Mine\ntiles: [{ type: number, label: Gadgets, object: gadget }]", $now, $now));
            self::getContainer()->get(DashboardShareRepository::class)->shareWithRole($mine, 'ROLE_CLERK');
        });
        // Pending: a super admin's (kept) and a clerk's (revoked).
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->invite('carla@example.com', $globex->id, 'anna@example.com', false, roles: ['ROLE_CLERK']);
        $this->command(['command' => 'rbac:assign', 'user' => 'dora@example.com', 'item' => 'ROLE_SUPER_ADMIN', '--workspace' => 'globex']);
        $users->invite('dora@example.com', $globex->id, 'anna@example.com', true);
        $settings = $this->connection->fetchOne('SELECT count(*) FROM core.setting_scoped WHERE tenant_id = ?', [$globex->number]);
        self::assertGreaterThan(0, $settings, 'Its theme is a setting of its own.');
        $files = self::getContainer()->get('record_files.storage');
        self::assertInstanceOf(FilesystemOperator::class, $files);
        $files->write(strtolower($globex->id).'/ab/stored.txt', 'bytes');

        self::assertSame(1, $this->console->run(['command' => 'workspace:reset', 'slug' => 'globex', '--confirm' => 'globe'], ['interactive' => false]));
        self::assertStringContainsString('Not confirmed', $this->console->getDisplay());
        self::assertMatchesRegularExpression('/objects\s+1\s/', $this->console->getDisplay(), 'What it holds is shown first.');
        self::assertMatchesRegularExpression('/records\s+1\s/', $this->console->getDisplay());
        self::assertNotFalse($this->connection->fetchOne('SELECT 1 FROM core.metadata_object WHERE workspace_id = ?', [$globex->id]), 'Nothing reset.');

        $this->command(['command' => 'workspace:reset', 'slug' => 'globex', '--confirm' => 'globex']);

        self::assertStringContainsString('Invitations revoked: carla@example.com', $this->console->getDisplay());
        self::assertSame($globex->id, $this->workspace('globex')->id, 'The same workspace.');
        self::assertFalse($files->fileExists(strtolower($globex->id).'/ab/stored.txt'), 'Its files\' bytes are gone.');
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM core.metadata_object WHERE workspace_id = ?', [$globex->id]));
        self::assertNull($this->connection->fetchOne('SELECT to_regclass(?)', [$globex->dataSchema.'.gadget']), 'Its table is gone.');
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM core.dashboard WHERE workspace_id = ?', [$globex->id]));
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM core.personal_dashboard WHERE workspace_id = ?', [$globex->id]));
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM core.personal_dashboard_share WHERE workspace_id = ?', [$globex->id]));
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM core.api_key WHERE workspace_id = ?', [$globex->id]));
        self::assertNotFalse(
            $this->connection->fetchOne(\sprintf("SELECT 1 FROM %s.auth_item WHERE name = 'admin.metadata'", $globex->dataSchema)),
            'Its permissions are made again.',
        );
        self::assertFalse($this->connection->fetchOne(\sprintf("SELECT 1 FROM %s.auth_item WHERE name = 'ROLE_CLERK'", $globex->dataSchema)));
        self::assertSame(
            ['anna@example.com' => 'ROLE_SUPER_ADMIN', 'dora@example.com' => 'ROLE_SUPER_ADMIN'],
            $this->connection->fetchAllKeyValue(\sprintf('SELECT user_id, item_name FROM %s.auth_assignment ORDER BY 1', $globex->dataSchema)),
            'The super admins keep their role, the others have none.',
        );
        self::assertSame(['anna@example.com', 'bruno@example.com'], $this->members($globex));
        self::assertSame(['dora@example.com'], array_map(static fn ($invitation): string => $invitation->email, $users->invitations($globex->id)));
        self::assertSame([], $users->invitations($globex->id)[0]->roles);
        self::assertSame($settings, $this->connection->fetchOne('SELECT count(*) FROM core.setting_scoped WHERE tenant_id = ?', [$globex->number]), 'Its settings stay.');

        // Empty, it works as a new workspace does.
        $this->command(['command' => 'metadata:object:create', 'name' => 'gadget', 'label-singular' => 'Gadget', 'label-plural' => 'Gadgets', '--workspace' => 'globex']);
        $this->command(['command' => 'metadata:list', '--workspace' => 'globex']);
        self::assertStringContainsString('gadget', $this->console->getDisplay());
    }

    public function testAResetRaisesWorkspaceCreatedAgainWhenAsked(): void
    {
        $this->command(['command' => 'workspace:create', 'slug' => 'globex']);
        $raised = [];
        self::getContainer()->get('event_dispatcher')->addListener(WorkspaceCreated::class, static function (WorkspaceCreated $event) use (&$raised): void {
            $raised[] = $event->workspace->slug;
        });

        $this->command(['command' => 'workspace:reset', 'slug' => 'globex', '--confirm' => 'globex']);
        self::assertSame([], $raised, 'Not unless asked.');

        $this->command(['command' => 'workspace:reset', 'slug' => 'globex', '--confirm' => 'globex', '--reprovision' => true]);
        self::assertSame(['globex'], $raised);
    }

    /**
     * workspace:run starts processes of their own, which don't see this test's transaction: the
     * workspaces are created, and deleted, by processes too, committed.
     */
    public function testACommandRunsForEachWorkspaceInAProcessOfItsOwn(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $slugs = ['run-a-'.$suffix, 'run-b-'.$suffix];
        try {
            foreach ($slugs as $slug) {
                $this->process(['workspace:create', $slug]);
            }
            // A model in the first one only: each run must see its own workspace's.
            $this->process(['metadata:object:create', 'gadget', 'Gadget', 'Gadgets', '--workspace='.$slugs[0]]);

            $this->command(['command' => 'workspace:run', '--only' => $slugs, 'command-line' => ['metadata:list']]);

            $display = $this->console->getDisplay();
            self::assertStringContainsString('Done for 2 workspaces.', $display);
            [$first, $second] = explode($slugs[1], substr($display, (int) strpos($display, $slugs[0])), 2);
            self::assertStringContainsString('gadget', $first);
            self::assertStringNotContainsString('gadget', $second);
        } finally {
            foreach ($slugs as $slug) {
                $this->process(['workspace:delete', $slug, '--confirm='.$slug], mustSucceed: false);
            }
            // The processes' commands are system commands: their lines in the system admins' log
            // are committed too, and the log's own tests count the lines.
            $this->process(['dbal:run-sql', \sprintf("DELETE FROM core.system_admin_log WHERE details->>'slug' IN ('%s')", implode("', '", $slugs))], mustSucceed: false);
        }
    }

    public function testACommandRunForAnUnknownWorkspaceIsRefused(): void
    {
        self::assertSame(1, $this->console->run(['command' => 'workspace:run', '--only' => ['initech'], 'command-line' => ['metadata:list']], ['interactive' => false]));
        self::assertStringContainsString('There is no workspace "initech".', $this->console->getDisplay());
    }

    /**
     * A command in a process of its own: its changes are committed, outside this test's
     * transaction.
     *
     * @param list<string> $arguments
     */
    private function process(array $arguments, bool $mustSucceed = true): void
    {
        $process = new Process([\PHP_BINARY, self::getContainer()->getParameter('kernel.project_dir').'/bin/console', ...$arguments, '--env=test', '--no-interaction']);
        $process->run();
        if ($mustSucceed) {
            self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(array $input): void
    {
        self::assertSame(0, $this->console->run($input, ['interactive' => false]), $this->console->getDisplay());
    }

    private function workspace(string $slug): Workspace
    {
        $workspace = self::getContainer()->get(WorkspaceRegistry::class)->bySlug($slug);
        self::assertInstanceOf(Workspace::class, $workspace);

        return $workspace;
    }

    /**
     * @return list<mixed>
     */
    private function members(Workspace $workspace): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT u.email FROM core.workspace_membership m JOIN core.app_user u ON u.id = m.user_id WHERE m.workspace_id = ? ORDER BY 1',
            [$workspace->id],
        );
    }
}
