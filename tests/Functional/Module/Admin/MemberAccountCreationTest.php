<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\Workspace\Workspace;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Mime\Email;

/**
 * An account made by a workspace's admin (docs/internal/user-creation-plan.md, phase 3): a member
 * of this workspace only, with roles the admin may give; an address that has an account gets an
 * invitation instead, said so, carrying the roles to its acceptance.
 */
final class MemberAccountCreationTest extends WebTestCase
{
    use CreatesWorkspaces;
    use SignsIn;

    private const string GIVEN = 'given by the admin 123';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->clearLimits();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::getContainer()->get(RbacManagerInterface::class)->addItem('ROLE_EDITOR', AuthItemType::ROLE);
    }

    protected function tearDown(): void
    {
        $this->clearLimits();
        parent::tearDown();
    }

    public function testCreatesAMemberWithAWelcomeLinkAndRoles(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/members');
        $this->client->clickLink('Create account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.md-side-nav__child[aria-current="page"]', 'Create account');

        $this->client->submitForm('Create the account', [
            'create_member[email]' => 'Dora@Example.com',
            'create_member[first_name]' => 'Dora',
            'create_member[mode]' => 'link',
            'create_member[roles]' => ['ROLE_EDITOR'],
        ]);
        self::assertResponseRedirects('/admin/members', 303);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Your account is ready', $email->getSubject());
        self::assertEmailTextBodyContains($email, 'http://localhost/password/reset/');

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'The account dora@example.com is created');
        self::assertStringStartsWith('http://localhost/password/reset/', (string) $crawler->filter('.md-flash input[readonly]')->attr('value'));
        self::assertContains('dora@example.com', $this->members());
        self::assertSame(['ROLE_EDITOR'], $this->rolesOf('dora@example.com'));
    }

    public function testCreatesAMemberWithAPasswordToChange(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/members/create');
        $this->client->submitForm('Create the account', ['create_member[email]' => 'dora@example.com', 'create_member[mode]' => 'password']);
        self::assertResponseStatusCodeSame(422);

        $this->client->submitForm('Create the account', ['create_member[email]' => 'dora@example.com', 'create_member[mode]' => 'password', 'create_member[password]' => self::GIVEN]);
        self::assertResponseRedirects('/admin/members', 303);
        self::assertEmailCount(0);
        self::assertTrue(true === self::getContainer()->get(Connection::class)->fetchOne('SELECT password_change_required FROM core.app_user WHERE email = ?', ['dora@example.com']));
        self::assertContains('dora@example.com', $this->members());
    }

    public function testAnAddressThatHasAnAccountGetsAnInvitationWithTheRoles(): void
    {
        self::signInAsSuperAdmin($this->client);
        $globex = self::createWorkspace(self::getContainer(), 'globex', 'Globex');
        self::useWorkspace(self::getContainer(), $globex);
        self::createUser('carla@example.com');
        self::useWorkspace(self::getContainer(), $this->workspace('default'));

        $this->client->request('GET', '/admin/members/create');
        $this->client->submitForm('Create the account', [
            'create_member[email]' => 'CARLA@example.com',
            'create_member[mode]' => 'password',
            'create_member[password]' => self::GIVEN,
            'create_member[roles]' => ['ROLE_EDITOR'],
        ]);
        self::assertResponseRedirects('/admin/members/invitations', 303);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString('invites you', (string) $email->getSubject());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'This address has an account already');
        self::assertSelectorTextContains('main table', 'ROLE_EDITOR');
        $link = (string) $crawler->filter('.md-flash input[readonly]')->attr('value');
        // Nothing assigned before the acceptance, nothing of the account changed.
        self::assertSame([], $this->rolesOf('carla@example.com'));
        self::assertFalse(true === self::getContainer()->get(Connection::class)->fetchOne('SELECT password_change_required FROM core.app_user WHERE email = ?', ['carla@example.com']));

        // She accepts with her own password, and holds the roles.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        $this->client->submitForm('Join', ['invitation[password]' => self::GIVEN]);
        self::assertResponseStatusCodeSame(422, 'The password given is not hers.');
        $this->client->submitForm('Join', ['invitation[password]' => self::PASSWORD]);
        self::assertResponseRedirects('/invitation/welcome', 303);
        self::assertContains('carla@example.com', $this->members());
        self::assertSame(['ROLE_EDITOR'], $this->rolesOf('carla@example.com'));
    }

    public function testARevokedInvitationLeavesNoRole(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::useWorkspace(self::getContainer(), self::createWorkspace(self::getContainer(), 'globex', 'Globex'));
        self::createUser('carla@example.com');
        self::useWorkspace(self::getContainer(), $this->workspace('default'));
        $this->client->request('GET', '/admin/members/create');
        $this->client->submitForm('Create the account', ['create_member[email]' => 'carla@example.com', 'create_member[roles]' => ['ROLE_EDITOR']]);

        $crawler = $this->client->request('GET', '/admin/members/invitations');
        $this->client->submit($crawler->selectButton('Revoke')->form());
        self::assertResponseRedirects('/admin/members/invitations', 303);
        self::assertSame([], $this->rolesOf('carla@example.com'));
    }

    public function testALesserAdminGivesOnlyTheRolesTheyHold(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_HR', AuthItemType::ROLE);
        self::signIn($this->client, 'hr@example.com', ['ROLE_HR']);
        $rbac->addChild('ROLE_HR', Permissions::MEMBERS);
        // Assigned to the address before it has an account: not the lesser admin's to hand over.
        $rbac->assign('dora@example.com', Permissions::SUPER_ADMIN_ROLE);

        $crawler = $this->client->request('GET', '/admin/members/create');
        // Theirs, and one whose permissions they all hold (none); never the super admin's.
        self::assertSelectorExists('input[name="create_member[roles][]"][value="ROLE_HR"]');
        self::assertSelectorNotExists('input[name="create_member[roles][]"][value="ROLE_SUPER_ADMIN"]');

        // A role they don't hold, forged: refused.
        $this->client->request('POST', '/admin/members/create', ['create_member' => [
            'email' => 'eve@example.com',
            'mode' => 'link',
            'roles' => [Permissions::SUPER_ADMIN_ROLE],
            '_token' => $crawler->filter('input[name="create_member[_token]"]')->attr('value'),
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertNotContains('eve@example.com', $this->members());

        $crawler = $this->client->request('GET', '/admin/members/create');
        $form = $crawler->selectButton('Create the account')->form(['create_member[email]' => 'dora@example.com']);
        // Checkboxes sharing a name are filled by position: tick the one by its value.
        $boxes = $form['create_member[roles]'];
        self::assertIsArray($boxes);
        foreach ($boxes as $box) {
            if ($box instanceof ChoiceFormField && ['ROLE_HR'] === $box->availableOptionValues()) {
                $box->tick();
            }
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/members', 303);
        self::assertSame(['ROLE_HR'], self::getContainer()->get(WorkspaceRolesInterface::class)->assignmentsOf('dora@example.com'));
    }

    public function testNeedsThePermissionToManageMembers(): void
    {
        self::signIn($this->client, 'editor@example.com', [Permissions::ADMINISTER]);
        $this->client->request('GET', '/admin/members/create');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return list<string>
     */
    private function rolesOf(string $email): array
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class)->rolesOf($email);
    }

    /**
     * @return list<string>
     */
    private function members(): array
    {
        return self::getContainer()->get(UserManagerInterface::class)->membersOf($this->workspace('default')->id);
    }

    private function workspace(string $slug): Workspace
    {
        $workspace = self::getContainer()->get(WorkspaceRegistry::class)->bySlug($slug);
        self::assertInstanceOf(Workspace::class, $workspace);

        return $workspace;
    }

    private function clearLimits(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }
}
