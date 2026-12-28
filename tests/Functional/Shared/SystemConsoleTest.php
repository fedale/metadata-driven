<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\Workspace\Workspace;
use App\Tests\Support\ReadsSystemAdminLog;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * The system console, console.localhost in the tests: its system admins, its workspaces
 * (docs/internal/tenant-admin-ui-plan.md, part B).
 */
final class SystemConsoleTest extends WebTestCase
{
    use ReadsSystemAdminLog;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }

    /**
     * Their tries counted here (wrong passwords) must not count in the next test class either.
     */
    protected function tearDown(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        parent::tearDown();
    }

    public function testOnlyASystemAdminSignsInToTheConsole(): void
    {
        self::createUser('anna@example.com');
        $this->systemAdmin('olga@example.com');

        $this->signInOnTheConsole('anna@example.com');
        $this->client->followRedirect();
        self::assertSelectorExists('.md-flash--error', 'A member of a workspace is no system admin.');

        $this->signInOnTheConsole('olga@example.com');
        self::assertResponseRedirects('/', 302);
        $this->client->followRedirect();
        self::assertResponseRedirects('/console', 302);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'default');
    }

    /**
     * Its pages have their styles and scripts: in development AssetMapper serves them through
     * the application, under /assets/.
     */
    public function testTheConsoleServesItsAssets(): void
    {
        $crawler = $this->client->request('GET', '/login', server: ['HTTP_HOST' => 'console.localhost']);
        $stylesheet = (string) $crawler->filter('link[rel="stylesheet"]')->first()->attr('href');
        self::assertStringStartsWith('/assets/', $stylesheet);

        $this->client->request('GET', $stylesheet, server: ['HTTP_HOST' => 'console.localhost']);

        self::assertResponseIsSuccessful();
    }

    public function testTheConsoleAndTheWorkspacesKeepToTheirHosts(): void
    {
        foreach (['/console', '/%63onsole'] as $path) {
            $this->client->request('GET', $path, server: ['HTTP_HOST' => 'localhost']);
            self::assertResponseStatusCodeSame(404, $path);
        }

        foreach (['/admin', '/admin/members', '/o/pet'] as $path) {
            $this->client->request('GET', $path, server: ['HTTP_HOST' => 'console.localhost']);
            self::assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testCreatesAWorkspaceWithItsPermissionsAndAnInvitedAdmin(): void
    {
        $this->signedInSystemAdmin();

        $crawler = $this->client->request('GET', '/console/workspaces/new');
        $this->client->submitForm('Create', ['new_workspace[slug]' => 'console', 'new_workspace[name]' => 'Console']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'is reserved');

        $this->client->submitForm('Create', ['new_workspace[slug]' => 'globex', 'new_workspace[name]' => 'Globex', 'new_workspace[admin_email]' => 'Dora@Example.com']);
        self::assertResponseRedirects('/console/workspaces/globex', 303);
        // The invitation by email, from the workspace, its link on the workspace's host.
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('dora@example.com', $email->getTo()[0]->getAddress());
        self::assertSame('Globex', $email->getFrom()[0]->getName());
        $crawler = $this->client->followRedirect();

        $globex = $this->workspace('globex');
        $link = (string) $crawler->filter('input[readonly]')->attr('value');
        self::assertStringStartsWith('http://globex.localhost/invitation/', $link);
        self::assertEmailTextBodyContains($email, $link);
        $connection = self::getContainer()->get(Connection::class);
        self::assertNotFalse($connection->fetchOne(\sprintf("SELECT 1 FROM %s.auth_item WHERE name = 'admin.members'", $globex->dataSchema)), 'Its permissions.');
        self::assertSame(['ROLE_SUPER_ADMIN'], $connection->fetchFirstColumn(\sprintf("SELECT item_name FROM %s.auth_assignment WHERE user_id = 'dora@example.com'", $globex->dataSchema)));
    }

    public function testSuspendsResumesAndDeletesAWorkspaceButNeverTheDefaultOne(): void
    {
        $this->signedInSystemAdmin();
        $this->client->request('GET', '/console/workspaces/new');
        $this->client->submitForm('Create', ['new_workspace[slug]' => 'globex', 'new_workspace[name]' => 'Globex']);
        $this->client->followRedirect();

        $this->client->submitForm('Suspend');
        self::assertFalse($this->workspace('globex')->active);
        $this->client->followRedirect();
        $this->client->submitForm('Resume');
        self::assertTrue($this->workspace('globex')->active);

        $this->client->followRedirect();
        $this->client->submitForm('Delete the workspace', ['delete_workspace[confirm]' => 'globe']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'Not confirmed');
        $this->client->submitForm('Delete the workspace', ['delete_workspace[confirm]' => 'globex']);
        self::assertResponseRedirects('/console', 303);
        self::assertNull(self::getContainer()->get(WorkspaceRegistry::class)->bySlug('globex'));

        $crawler = $this->client->request('GET', '/console/workspaces/default');
        self::assertCount(0, $crawler->filter('form[name="delete_workspace"]'));
        $this->client->request('POST', '/console/workspaces/default/delete');
        self::assertResponseStatusCodeSame(403);
    }

    public function testResetsAWorkspaceOnceConfirmedAndKeepsItsInvitedAdmin(): void
    {
        $this->signedInSystemAdmin();
        $this->client->request('GET', '/console/workspaces/new');
        $this->client->submitForm('Create', ['new_workspace[slug]' => 'globex', 'new_workspace[name]' => 'Globex', 'new_workspace[admin_email]' => 'dora@example.com']);
        $globex = $this->workspace('globex');
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(\sprintf("INSERT INTO %s.auth_item (name, type, created_at, updated_at) VALUES ('ROLE_CLERK', 'role', now(), now())", $globex->dataSchema));
        self::getContainer()->get(UserManagerInterface::class)->invite('carla@example.com', $globex->id, 'dora@example.com', false, roles: ['ROLE_CLERK']);

        $crawler = $this->client->request('GET', '/console/workspaces/globex');
        self::assertSelectorTextContains('main', 'Reset the workspace');
        self::assertSelectorNotExists('#reset dl', 'Counted on request only.');
        $crawler = $this->client->click($crawler->selectLink('Count what it holds')->link());
        self::assertSelectorTextContains('#reset dl', 'Roles');
        $roles = $connection->fetchOne(\sprintf("SELECT count(*) FROM %s.auth_item WHERE type = 'role'", $globex->dataSchema));
        self::assertIsInt($roles);
        self::assertSame((string) $roles, $crawler->filter('#reset dt:contains("Roles") + dd')->text(), 'Its roles, the clerk among them.');
        self::assertCount(1, $crawler->filter('form[name="reset_workspace"]'));
        $this->client->submitForm('Reset the workspace', ['reset_workspace[confirm]' => 'globe']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'nothing was reset');
        self::assertNotFalse($connection->fetchOne(\sprintf("SELECT 1 FROM %s.auth_item WHERE name = 'ROLE_CLERK'", $globex->dataSchema)));

        $this->client->submitForm('Reset the workspace', ['reset_workspace[confirm]' => 'globex']);
        self::assertResponseRedirects('/console/workspaces/globex', 303);
        $line = self::systemAdminLine('workspace.reset');
        self::assertSame('done', $line->context['outcome']);
        $details = $line->context['details'];
        self::assertIsArray($details);
        self::assertSame(['dora@example.com'], $details['super_admins']);
        self::assertSame(['carla@example.com'], $details['invitations_revoked']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Workspace globex reset.');

        self::assertFalse($connection->fetchOne(\sprintf("SELECT 1 FROM %s.auth_item WHERE name = 'ROLE_CLERK'", $globex->dataSchema)));
        self::assertSame(['ROLE_SUPER_ADMIN'], $connection->fetchFirstColumn(\sprintf("SELECT item_name FROM %s.auth_assignment WHERE user_id = 'dora@example.com'", $globex->dataSchema)));
        $invitations = self::getContainer()->get(UserManagerInterface::class)->invitations($globex->id);
        self::assertSame(['dora@example.com'], array_map(static fn ($invitation): string => $invitation->email, $invitations), 'The invited admin can still accept.');

        // The default workspace is reset too, unlike deleted.
        $crawler = $this->client->request('GET', '/console/workspaces/default');
        self::assertCount(1, $crawler->filter('form[name="reset_workspace"]'));
    }

    public function testPutsAWorkspaceOnAPlan(): void
    {
        $this->signedInSystemAdmin();
        $this->client->request('GET', '/console/workspaces/default');
        self::assertSelectorTextContains('.md-workspace-usage', 'Plan Unlimited: no limit on workflow steps.');

        $this->client->submitForm('Change the plan', ['workspace_plan[plan]' => 'starter']);
        $this->client->followRedirect();

        self::assertSame('starter', $this->workspace('default')->plan);
        self::assertSelectorTextContains('.md-workspace-usage', 'Plan Starter: 0 workflow steps this month, of 5000 (0%).');
    }

    public function testMakesAMemberSuperAdminAndRemovesThem(): void
    {
        self::createUser('bruno@example.com');
        $this->signedInSystemAdmin();
        $key = substr(hash('sha256', 'bruno@example.com'), 0, 12);

        $crawler = $this->client->request('GET', '/console/workspaces/default');
        $this->client->submit($crawler->filter(\sprintf('form[name="admin_%s"]', $key))->form());
        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(['ROLE_SUPER_ADMIN'], $connection->fetchFirstColumn("SELECT item_name FROM data.auth_assignment WHERE user_id = 'bruno@example.com'"));

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter(\sprintf('form[name="remove_%s"]', $key))->form());
        self::assertNotContains('bruno@example.com', self::getContainer()->get(UserManagerInterface::class)->membersOf($this->workspace('default')->id));
    }

    public function testRenamesAWorkspaceButNotItsSlug(): void
    {
        $this->signedInSystemAdmin();
        $this->client->request('GET', '/console/workspaces/default');

        $this->client->submitForm('Rename', ['rename_workspace[name]' => ' Acme Corp ']);
        self::assertResponseRedirects('/console/workspaces/default', 303);
        // Read before the next request, which boots a new kernel with an empty log.
        self::assertSystemAdminLogged('workspace.renamed', 'default', ['name' => 'Acme Corp']);
        $this->client->followRedirect();
        self::assertSame('Acme Corp', $this->workspace('default')->name);
        self::assertSelectorTextContains('h1', 'Acme Corp');

        $this->client->submitForm('Rename', ['rename_workspace[name]' => '   ']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', '1 to 255 characters');
        self::assertSame('Acme Corp', $this->workspace('default')->name);
    }

    /**
     * The log's page: the console's actions, the newest first, filtered from a workspace's page.
     */
    public function testShowsTheLogAndFiltersItByWorkspace(): void
    {
        $this->signedInSystemAdmin();
        $crawler = $this->client->request('GET', '/console/workspaces/new');
        $this->client->submitForm('Create', ['new_workspace[slug]' => 'beta', 'new_workspace[name]' => 'Beta']);
        $this->client->request('GET', '/console/workspaces/default');
        $this->client->submitForm('Rename', ['rename_workspace[name]' => 'Acme Corp']);

        $crawler = $this->client->request('GET', '/console/log');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr')->each(static fn ($row): string => $row->text());
        self::assertCount(3, $rows);
        self::assertStringContainsString('workspace.renamed', $rows[0], 'The newest first.');
        self::assertStringContainsString('olga@example.com', $rows[0]);
        self::assertStringContainsString('name: Acme Corp', $rows[0]);
        self::assertStringContainsString('workspace.created', $rows[1]);
        self::assertStringContainsString('console.signed_in', $rows[2]);
        // The grid sorts by time, newest first, as its header says (a sort the bundle knows: not SORT_DESC).
        self::assertSelectorExists('th[data-col-key="at"].sorted--desc');

        $crawler = $this->client->request('GET', '/console/workspaces/beta');
        $this->client->click($crawler->selectLink('Its log')->link());
        self::assertResponseIsSuccessful();
        $rows = $this->client->getCrawler()->filter('tbody tr')->each(static fn ($row): string => $row->text());
        self::assertCount(1, $rows);
        self::assertStringContainsString('workspace.created', $rows[0]);
    }

    public function testRecordsTheSignInsToTheConsoleAcceptedAndRefused(): void
    {
        $this->systemAdmin('olga@example.com');
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => 'not-the-password']);
        $refused = self::systemAdminLine('console.signed_in');
        self::assertSame('refused', $refused->context['outcome']);
        self::assertSame(['email' => 'olga@example.com'], $refused->context['subject']);

        $this->signInOnTheConsole('olga@example.com');
        $accepted = self::systemAdminLine('console.signed_in');
        self::assertSame('done', $accepted->context['outcome']);
        self::assertSame('olga@example.com', $accepted->context['actor']);
    }

    public function testRecordsARefusalWithItsReason(): void
    {
        $this->signedInSystemAdmin();
        $this->client->request('GET', '/console/workspaces/default');
        $this->client->submitForm('Rename', ['rename_workspace[name]' => '   ']);

        $line = self::systemAdminLine('workspace.renamed');
        self::assertSame('refused', $line->context['outcome']);
        self::assertSame(['name' => '', 'reason' => 'name_invalid'], $line->context['details']);
    }

    public function testAWorkspacesSignInIsNotTheSystems(): void
    {
        self::createUser('anna@example.com');
        $this->client->request('GET', '/login', server: ['HTTP_HOST' => 'localhost']);
        $this->client->submitForm('Sign in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);

        self::assertSame([], self::systemAdminLines('console.signed_in'));
    }

    public function testTheLogIsTheSystemAdminsOnly(): void
    {
        self::createUser('anna@example.com');
        $this->client->request('GET', '/console/log', server: ['HTTP_HOST' => 'console.localhost']);
        self::assertResponseRedirects();

        $this->client->request('GET', '/console/log', server: ['HTTP_HOST' => 'localhost']);
        self::assertResponseStatusCodeSame(404, 'The console\'s paths answer on its host only.');
    }

    /**
     * @param array<string, mixed> $details
     */
    private static function assertSystemAdminLogged(string $action, string $slug, array $details): void
    {
        $line = self::systemAdminLine($action);
        self::assertSame('olga@example.com', $line->context['actor']);
        $workspace = $line->context['workspace'];
        self::assertIsArray($workspace);
        self::assertSame($slug, $workspace['slug']);
        self::assertSame($details, $line->context['details']);
    }

    public function testListsThePendingInvitationsAndRevokesOneWithTheRoleItGave(): void
    {
        $this->signedInSystemAdmin();
        $this->client->request('GET', '/console/workspaces/default');
        $this->client->submitForm('Invite', ['invite_admin[email]' => 'dora@example.com']);
        $crawler = $this->client->followRedirect();
        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(['ROLE_SUPER_ADMIN'], $connection->fetchFirstColumn("SELECT item_name FROM data.auth_assignment WHERE user_id = 'dora@example.com'"));
        $users = self::getContainer()->get(UserManagerInterface::class);
        $invitations = $users->invitations($this->workspace('default')->id);
        self::assertCount(1, $invitations);
        self::assertSelectorTextContains('main', 'Pending invitations');
        self::assertSelectorTextContains('main', 'dora@example.com');

        $this->client->submit($crawler->filter(\sprintf('form[name="revoke_%s"]', $invitations[0]->id))->form());
        self::assertResponseRedirects('/console/workspaces/default', 303);
        $this->client->followRedirect();

        self::assertSame([], $users->invitations($this->workspace('default')->id));
        self::assertSelectorTextNotContains('main', 'Pending invitations');
        self::assertSame([], $connection->fetchFirstColumn("SELECT item_name FROM data.auth_assignment WHERE user_id = 'dora@example.com'"), 'The role the invitation gave ahead goes with it.');
    }

    public function testRevokingAnInvitationTakesTheRoleBackWhoeverTheInviterIsToday(): void
    {
        $this->signedInSystemAdmin();
        $this->client->request('GET', '/console/workspaces/default');
        $this->client->submitForm('Invite', ['invite_admin[email]' => 'dora@example.com']);
        $users = self::getContainer()->get(UserManagerInterface::class);
        $workspace = $this->workspace('default')->id;
        // The role given ahead stays on the email; the invitation is now one nobody of the
        // console sent, as it is once its inviter is a system admin no more.
        self::createUser('bruno@example.com');
        $users->invite('dora@example.com', $workspace, 'bruno@example.com', true, true);
        $invitations = $users->invitations($workspace);
        self::assertCount(1, $invitations);

        $crawler = $this->client->request('GET', '/console/workspaces/default');
        $this->client->submit($crawler->filter(\sprintf('form[name="revoke_%s"]', $invitations[0]->id))->form());

        self::assertSame([], $users->invitations($workspace));
        self::assertSame([], self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT item_name FROM data.auth_assignment WHERE user_id = 'dora@example.com'"));
    }

    public function testDeactivatesAMembersAccountEverywhereAndActivatesItAgain(): void
    {
        self::createUser('bruno@example.com');
        $this->signedInSystemAdmin();
        $key = substr(hash('sha256', 'bruno@example.com'), 0, 12);

        $crawler = $this->client->request('GET', '/console/workspaces/default');
        self::assertCount(0, $crawler->filter(\sprintf('form[name="activation_%s"]', substr(hash('sha256', 'olga@example.com'), 0, 12))), 'Never your own account.');
        $this->client->submit($crawler->filter(\sprintf('form[name="activation_%s"]', $key))->form());
        $crawler = $this->client->followRedirect();
        self::assertFalse($this->isActive('bruno@example.com'));
        self::assertSelectorTextContains('#members td:first-child .md-badge', 'deactivated');

        // Signing in to the workspace fails as a wrong password does: on its host, whose cookies
        // are not the console's.
        $this->client->setServerParameter('HTTP_HOST', 'localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'bruno@example.com', 'password' => self::PASSWORD]);
        $this->client->followRedirect();
        self::assertSelectorExists('.md-flash--error');
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');

        $this->client->submit($crawler->filter(\sprintf('form[name="activation_%s"]', $key))->form());
        self::assertTrue($this->isActive('bruno@example.com'));
    }

    public function testASystemAdminNeverDeactivatesTheirOwnAccount(): void
    {
        $this->signedInSystemAdmin();
        self::getContainer()->get(UserManagerInterface::class)->addToWorkspace('olga@example.com', $this->workspace('default')->id);

        $this->client->request('POST', \sprintf('/console/workspaces/default/members/%s/activation', substr(hash('sha256', 'olga@example.com'), 0, 12)));

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isActive('olga@example.com'));
    }

    /**
     * Every action of the console checks its CSRF token: a request forged elsewhere does nothing.
     */
    public function testAForgedRequestChangesNothing(): void
    {
        self::createUser('bruno@example.com');
        $this->signedInSystemAdmin();
        $key = substr(hash('sha256', 'bruno@example.com'), 0, 12);
        $default = $this->workspace('default');

        $this->client->request('POST', '/console/workspaces/default/status', ['status' => []]);
        $this->client->request('POST', \sprintf('/console/workspaces/default/members/%s/admin', $key), ['admin_'.$key => []]);
        $this->client->request('POST', \sprintf('/console/workspaces/default/members/%s/remove', $key), ['remove_'.$key => []]);
        $this->client->request('POST', \sprintf('/console/workspaces/default/members/%s/activation', $key), ['activation_'.$key => []]);
        $this->client->request('POST', '/console/workspaces/default/rename', ['rename_workspace' => ['name' => 'Forged']]);

        self::assertTrue($this->workspace('default')->active);
        self::assertNotSame('Forged', $this->workspace('default')->name);
        self::assertTrue($this->isActive('bruno@example.com'));
        self::assertSame([], self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT item_name FROM data.auth_assignment WHERE user_id = 'bruno@example.com'"));
        self::assertContains('bruno@example.com', self::getContainer()->get(UserManagerInterface::class)->membersOf($default->id));
    }

    public function testRevokingTheFlagSignsTheSystemAdminOut(): void
    {
        $this->signedInSystemAdmin();
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin('olga@example.com', false);

        $this->client->request('GET', '/console');

        self::assertResponseRedirects('/login', 302);
    }

    public function testSigningInIsThrottled(): void
    {
        self::createUser('anna@example.com');
        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('GET', '/login');
            $this->client->submitForm('Sign in', ['email' => 'anna@example.com', 'password' => 'not her password at all']);
        }

        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.md-flash--error', 'Too many');
    }

    /**
     * Read from the database: the kernel of a request before holds the account as it was.
     */
    private function isActive(string $email): bool
    {
        return true === self::getContainer()->get(Connection::class)->fetchOne('SELECT is_active FROM core.app_user WHERE email = ?', [$email]);
    }

    private function systemAdmin(string $email): void
    {
        self::createUser($email);
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin($email, true);
    }

    private function signedInSystemAdmin(): void
    {
        $this->systemAdmin('olga@example.com');
        $this->signInOnTheConsole('olga@example.com');
        self::assertResponseRedirects('/', 302);
    }

    private function signInOnTheConsole(string $email): void
    {
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => $email, 'password' => self::PASSWORD]);
    }

    private function workspace(string $slug): Workspace
    {
        $workspace = self::getContainer()->get(WorkspaceRegistry::class)->bySlug($slug);
        self::assertInstanceOf(Workspace::class, $workspace);

        return $workspace;
    }
}
