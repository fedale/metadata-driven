<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * /admin/roles: what each role of the workspace gives (docs/internal/tenant-admin-ui-plan.md,
 * part D), and no way to more power.
 */
final class AdminRoleControllerTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::getContainer()->get(MetadataManagerInterface::class)->createObject('pet', 'Pet', 'Pets');
    }

    public function testCreatesEditsAndDeletesARole(): void
    {
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/admin/roles/new');
        $this->client->submitForm('Create', ['new_role[name]' => 'pet reader']);
        self::assertResponseStatusCodeSame(422, 'A malformed name.');

        $this->submitPermissions('Create', ['new_role[name]' => 'ROLE_PET_READER', 'new_role[description]' => 'Reads the pets'], [Permissions::record('pet', RecordAction::Read)]);
        self::assertSame([Permissions::record('pet', RecordAction::Read)], $this->roles()->permissionsOf('ROLE_PET_READER'));

        $this->client->request('GET', '/admin/roles/ROLE_PET_READER');
        $this->submitPermissions('Save', [], [Permissions::record('pet', RecordAction::Read), Permissions::record('pet', RecordAction::Create)]);
        self::assertSame([Permissions::record('pet', RecordAction::Create), Permissions::record('pet', RecordAction::Read)], $this->roles()->permissionsOf('ROLE_PET_READER'));

        $crawler = $this->client->request('GET', '/admin/roles');
        $this->client->submit($crawler->filter('form[name="delete_role_pet_reader"]')->form());
        self::assertArrayNotHasKey('ROLE_PET_READER', $this->roles()->roles());
    }

    /**
     * The name is typed after a fixed ROLE_: in capitals whatever the case typed, and a ROLE_
     * pasted anyway not doubled.
     */
    public function testANewRoleIsNamedAfterAFixedPrefix(): void
    {
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/roles/new');
        self::assertSame('ROLE_', $crawler->filter('.md-prefixed__prefix')->text());
        self::assertSelectorExists('.md-prefixed input[name="new_role[name]"][maxlength="59"]');

        $this->client->submitForm('Create', ['new_role[name]' => ' pet_keeper ']);
        self::assertArrayHasKey('ROLE_PET_KEEPER', $this->roles()->roles());

        $this->client->request('GET', '/admin/roles/new');
        $this->client->submitForm('Create', ['new_role[name]' => 'ROLE_VET']);
        self::assertArrayHasKey('ROLE_VET', $this->roles()->roles());
        self::assertArrayNotHasKey('ROLE_ROLE_VET', $this->roles()->roles());

        // A name to correct comes back as it will be saved, without its prefix.
        $this->client->request('GET', '/admin/roles/new');
        $crawler = $this->client->submitForm('Create', ['new_role[name]' => 'role_pet keeper']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('PET KEEPER', $crawler->filter('input[name="new_role[name]"]')->attr('value'));
    }

    /**
     * A role's page lays its record permissions out as a grid: an object per row, Create, View,
     * Edit, Delete and Share per column, each cell a checkbox ticked when the role allows it.
     */
    public function testAnExistingRoleShowsItsPermissionsAsAMatrix(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_PET_READER', AuthItemType::ROLE);
        $rbac->addChild('ROLE_PET_READER', Permissions::record('pet', RecordAction::Read));
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_PET_READER');

        self::assertResponseIsSuccessful();
        self::assertSame(['Object', 'Create', 'View', 'Edit', 'Delete', 'Share'], $crawler->filter('.md-perm-matrix thead th')->each(static fn ($th): string => trim($th->text())));
        $pets = $crawler->filter('.md-perm-matrix tbody tr')->reduce(static fn ($tr): bool => 'Pets' === trim($tr->filter('.md-perm-matrix__label')->text()));
        self::assertCount(1, $pets);
        $cells = $pets->filter('td');
        self::assertCount(5, $cells);
        foreach ([RecordAction::Create, RecordAction::Read, RecordAction::Update, RecordAction::Delete, RecordAction::Share] as $i => $action) {
            $input = $cells->eq($i)->filter('input[type="checkbox"][name="role[permissions][]"]');
            self::assertSame(Permissions::record('pet', $action), $input->attr('value'));
            self::assertSame(RecordAction::Read === $action, null !== $input->attr('checked'), $action->value);
        }
        // "all / none" beside the name, shown by the script; the form's reset at the foot.
        self::assertSame(['role-matrix#all', 'role-matrix#none'], $pets->filter('th button')->each(static fn ($button): string => (string) $button->attr('data-action')));
        self::assertSame('Allow every action on Pets', $pets->filter('th button')->first()->attr('aria-label'));
        self::assertSame('Reset to default', trim($crawler->filter('.md-perm-matrix button[type="reset"]')->text()));
        // The other permissions, under the grid, and each checkbox once.
        self::assertCount(1, $crawler->filter(\sprintf('input[value="%s"]', Permissions::ROLES)));
        self::assertCount(1, $crawler->filter(\sprintf('input[value="%s"]', Permissions::record('pet', RecordAction::Read))));
    }

    public function testEachPageOfTheRolesHasItsEntryInTheSidebar(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_PET_READER', AuthItemType::ROLE);
        $rbac->addChild('ROLE_PET_READER', Permissions::record('pet', RecordAction::Read));
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/roles');
        self::assertSelectorTextSame('.md-side-nav__item--current', 'Roles & Permissions');
        self::assertSame(['Roles', 'Add role', 'Permissions'], $crawler->filter('details.md-side-nav__group[open] .md-side-nav__child')->each(static fn ($link): string => trim($link->text())));
        self::assertSame('/admin/roles/new', $crawler->filter('.md-page__header a.gv-btn-primary')->attr('href'));
        foreach (['/admin/roles' => 'Roles', '/admin/roles/new' => 'Add role', '/admin/roles/permissions' => 'Permissions', '/admin/roles/ROLE_PET_READER' => 'Roles'] as $url => $current) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSelectorTextSame('.md-side-nav__child[aria-current="page"]', $current, $url);
        }

        // Every permission, with the roles giving it.
        $crawler = $this->client->request('GET', '/admin/roles/permissions');
        $row = $crawler->filter('tr')->reduce(static fn ($tr): bool => str_contains($tr->text(), Permissions::record('pet', RecordAction::Read)));
        self::assertCount(1, $row);
        self::assertStringContainsString('ROLE_PET_READER', $row->text());
    }

    public function testARoleHeldBySomeoneIsNotDeleted(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_PET_READER', AuthItemType::ROLE);
        self::createUser('bruno@example.com');
        $rbac->assign('bruno@example.com', 'ROLE_PET_READER');
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/roles');
        self::assertCount(0, $crawler->filter('form[name="delete_role_pet_reader"]'));
        $this->client->request('POST', '/admin/roles/ROLE_PET_READER/delete');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheSuperAdminRoleIsNeverEditedHere(): void
    {
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/admin/roles/ROLE_SUPER_ADMIN');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * An admin of the roles who isn't a super admin: only what they hold, and nothing of those
     * above them.
     */
    public function testALesserAdminGivesOnlyWhatTheyHold(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_ROLES', AuthItemType::ROLE);
        $rbac->addItem('ROLE_EDITOR', AuthItemType::ROLE);
        self::signIn($this->client, 'boss@example.com', [Permissions::SUPER_ADMIN_ROLE, 'ROLE_EDITOR']);
        $rbac->addChild('ROLE_ROLES', Permissions::ROLES);
        $rbac->addChild('ROLE_ROLES', Permissions::record('pet', RecordAction::Read));
        $rbac->addChild('ROLE_EDITOR', Permissions::record('pet', RecordAction::Read));
        $rbac->addItem('ROLE_DESIGNER', AuthItemType::ROLE);
        $rbac->addChild('ROLE_DESIGNER', Permissions::ADMINISTER);
        self::signIn($this->client, 'lena@example.com', ['ROLE_ROLES']);

        $crawler = $this->client->request('GET', '/admin/roles/new');
        $offered = $crawler->filter('form[name="new_role"] input[name="new_role[permissions][]"]')->each(static fn ($input): string => (string) $input->attr('value'));
        self::assertEqualsCanonicalizing([Permissions::ROLES, Permissions::record('pet', RecordAction::Read)], $offered);
        // The pets' other actions are in the grid all the same: denied, not offered.
        self::assertCount(4, $crawler->filter('.md-perm-matrix tbody tr')->reduce(static fn ($tr): bool => 'Pets' === trim($tr->filter('.md-perm-matrix__label')->text()))->filter('.md-perm-matrix__toggle--fixed[title="You don\'t hold this permission: denied."]'));

        // A permission she doesn't hold, forged in: no valid form, no role.
        $token = (string) $crawler->filter('form[name="new_role"] input[name="new_role[_token]"]')->attr('value');
        $this->client->request('POST', '/admin/roles/new', ['new_role' => ['name' => 'ROLE_SNEAKY', 'permissions' => [Permissions::ADMINISTER], '_token' => $token]]);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayNotHasKey('ROLE_SNEAKY', $this->roles()->roles());

        // A role giving what she doesn't hold, and one held by the boss above her.
        foreach (['ROLE_DESIGNER', 'ROLE_EDITOR'] as $role) {
            $this->client->request('GET', '/admin/roles/'.$role);
            self::assertResponseStatusCodeSame(403, $role);
        }
    }

    /**
     * Through the hierarchy too: a role within one held above is out of reach, and a role within
     * another is not deleted from here (it would change the other).
     */
    public function testARoleWithinAnotherIsGuardedAsTheOther(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_ROLES', AuthItemType::ROLE);
        $rbac->addItem('ROLE_READER', AuthItemType::ROLE);
        $rbac->addItem('ROLE_MANAGER', AuthItemType::ROLE);
        self::signIn($this->client, 'boss@example.com', [Permissions::SUPER_ADMIN_ROLE, 'ROLE_MANAGER']);
        $rbac->addChild('ROLE_ROLES', Permissions::ROLES);
        $rbac->addChild('ROLE_ROLES', Permissions::record('pet', RecordAction::Read));
        $rbac->addChild('ROLE_READER', Permissions::record('pet', RecordAction::Read));
        $rbac->addChild('ROLE_MANAGER', 'ROLE_READER');            // the boss reads through it
        self::signIn($this->client, 'lena@example.com', ['ROLE_ROLES']);

        $crawler = $this->client->request('GET', '/admin/roles');
        self::assertCount(0, $crawler->filter('form[name="delete_role_reader"]'));
        $this->client->request('GET', '/admin/roles/ROLE_READER');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/roles/ROLE_READER/delete');
        self::assertResponseStatusCodeSame(403);
        self::assertArrayHasKey('ROLE_READER', $this->roles()->roles());
    }

    /**
     * Holders who aren't members (removed, keeping their roles; or given a role ahead of their
     * account) count all the same.
     */
    public function testARoleHeldBySomeoneOutsideTheMembersIsGuardedToo(): void
    {
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        $rbac->addItem('ROLE_ROLES', AuthItemType::ROLE);
        $rbac->addItem('ROLE_READER', AuthItemType::ROLE);
        self::signIn($this->client, 'lena@example.com', ['ROLE_ROLES']);
        $rbac->addChild('ROLE_ROLES', Permissions::ROLES);
        $rbac->addChild('ROLE_ROLES', Permissions::record('pet', RecordAction::Read));
        $rbac->addChild('ROLE_READER', Permissions::record('pet', RecordAction::Read));
        // No member: an email given roles ahead of its account, one of them beyond Lena.
        $rbac->assign('former@example.com', 'ROLE_READER');
        $rbac->assign('former@example.com', Permissions::SUPER_ADMIN_ROLE);

        $this->client->request('GET', '/admin/roles/ROLE_READER');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/roles/ROLE_READER/delete');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * A role including others gives what they give: chosen on Add role and on its own page, where
     * the grid marks what comes from them, with conditions only when every one has some.
     */
    public function testARoleIncludesOthers(): void
    {
        $read = Permissions::record('pet', RecordAction::Read);
        $update = Permissions::record('pet', RecordAction::Update);
        $this->roles()->createRole('ROLE_READER', 'Reads the pets', [$read]);
        $this->roles()->createRole('ROLE_OWN_READER', null, [$update]);
        self::getContainer()->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_OWN_READER', 'pet', RecordAction::Read, fields: ['id']));
        // What it includes in turn counts too.
        $this->roles()->createRole('ROLE_CLERK', null, []);
        $this->roles()->setChildRoles('ROLE_CLERK', ['ROLE_OWN_READER']);
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/admin/roles/new');
        self::assertSelectorTextContains('.md-role-includes', 'Reads the pets');
        $this->submitPermissions('Create', ['new_role[name]' => 'DESK'], ['ROLE_CLERK']);
        self::assertSame(['ROLE_CLERK'], $this->roles()->childRolesOf('ROLE_DESK'));
        self::assertSame([], $this->roles()->permissionsOf('ROLE_DESK'));
        self::assertSelectorTextContains('.md-table', 'Includes ROLE_CLERK.');

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_DESK');
        // Never itself, nor the super admin role.
        self::assertEqualsCanonicalizing(['ROLE_CLERK', 'ROLE_OWN_READER', 'ROLE_READER'], $this->included($crawler));
        $cell = $crawler->filter(\sprintf('td[data-permission="%s"]', $read));
        self::assertSame('Given by ROLE_CLERK, with conditions', $cell->filter('[data-inherited-text]')->text());
        self::assertStringContainsString('md-perm-matrix__cell--inherited-custom', (string) $cell->attr('class'));
        self::assertNull($cell->filter('input')->attr('checked'), 'Not a permission of its own.');
        self::assertSame('Given by ROLE_CLERK', $crawler->filter(\sprintf('td[data-permission="%s"] [data-inherited-text]', $update))->text());
        self::assertSame('', $crawler->filter(\sprintf('td[data-permission="%s"] [data-inherited-text]', Permissions::record('pet', RecordAction::Delete)))->text());

        $this->submitPermissions('Save', [], ['ROLE_CLERK', 'ROLE_READER']);
        self::assertSame(['ROLE_CLERK', 'ROLE_READER'], $this->roles()->childRolesOf('ROLE_DESK'));
        $crawler = $this->client->request('GET', '/admin/roles/ROLE_DESK');
        $cell = $crawler->filter(\sprintf('td[data-permission="%s"]', $read));
        self::assertSame('Given by ROLE_CLERK, ROLE_READER', $cell->filter('[data-inherited-text]')->text(), 'The widest wins.');
        self::assertStringNotContainsString('inherited-custom', (string) $cell->attr('class'));

        // A role containing this one is no choice: a circle.
        $crawler = $this->client->request('GET', '/admin/roles/ROLE_OWN_READER');
        self::assertSame(['ROLE_READER'], $this->included($crawler));
        $token = (string) $crawler->filter('input[name="role[_token]"]')->attr('value');
        $this->client->request('POST', '/admin/roles/ROLE_OWN_READER', ['role' => ['roles' => ['ROLE_DESK'], '_token' => $token]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->roles()->childRolesOf('ROLE_OWN_READER'));

        $this->client->request('GET', '/admin/roles/ROLE_DESK');
        $this->submitPermissions('Save', [], []);
        self::assertSame([], $this->roles()->childRolesOf('ROLE_DESK'));
    }

    /**
     * Including a role gives what it gives: only one you could give, and one you couldn't,
     * included already, is neither offered nor lost on save.
     */
    public function testALesserAdminIncludesOnlyRolesTheyCouldGive(): void
    {
        $read = Permissions::record('pet', RecordAction::Read);
        $this->roles()->createRole('ROLE_ROLES', null, []);
        self::signIn($this->client, 'lena@example.com', ['ROLE_ROLES']); // makes the admin's permissions
        $this->roles()->setPermissions('ROLE_ROLES', [Permissions::ROLES, $read]);
        $this->roles()->createRole('ROLE_READER', null, [$read]);
        $this->roles()->createRole('ROLE_DESIGNER', null, [Permissions::ADMINISTER]);
        $this->roles()->createRole('ROLE_HIDDEN', null, []);
        $this->roles()->setChildRoles('ROLE_HIDDEN', ['ROLE_DESIGNER']);
        $this->roles()->createRole('ROLE_DESK', null, []);
        $this->roles()->setChildRoles('ROLE_DESK', ['ROLE_DESIGNER']);

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_DESK');
        self::assertEqualsCanonicalizing(['ROLE_READER', 'ROLE_ROLES'], $this->included($crawler));
        self::assertSame('ROLE_DESIGNER', $crawler->filter('.md-role-includes input[disabled]')->closest('li')?->attr('data-role'));
        $this->submitPermissions('Save', [], ['ROLE_READER']);
        self::assertSame(['ROLE_DESIGNER', 'ROLE_READER'], $this->roles()->childRolesOf('ROLE_DESK'));

        // Forged in, plainly or through a role including it: refused on both pages.
        foreach (['ROLE_DESIGNER', 'ROLE_HIDDEN', Permissions::SUPER_ADMIN_ROLE] as $role) {
            foreach (['/admin/roles/new' => 'new_role', '/admin/roles/ROLE_READER' => 'role'] as $url => $form) {
                $crawler = $this->client->request('GET', $url);
                $token = (string) $crawler->filter(\sprintf('input[name="%s[_token]"]', $form))->attr('value');
                $this->client->request('POST', $url, [$form => ['roles' => [$role], '_token' => $token] + ('new_role' === $form ? ['name' => 'SNEAKY'] : [])]);
                self::assertResponseStatusCodeSame(422, $role.' on '.$url);
            }
        }
        self::assertArrayNotHasKey('ROLE_SNEAKY', $this->roles()->roles());
        self::assertSame([], $this->roles()->childRolesOf('ROLE_READER'));
    }

    /**
     * A portal role, apart on the page: created from its own button, offered records and fields
     * only, and portal roles only to include.
     */
    public function testAPortalRoleIsMadeApartAndGivesRecordsOnly(): void
    {
        $this->roles()->createRole('ROLE_CLERK', null, []);
        $this->roles()->createRole('ROLE_CUSTOMER', null, [], RoleAudience::Portal);
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/roles');
        self::assertSelectorTextContains('#portal-roles', 'Portal roles');
        $tables = $crawler->filter('table.md-table');
        self::assertCount(2, $tables);
        self::assertCount(0, $tables->first()->filter('a[href="/admin/roles/ROLE_CUSTOMER"]'));
        self::assertCount(1, $tables->last()->filter('a[href="/admin/roles/ROLE_CUSTOMER"]'));
        $this->client->clickLink('Add portal role');
        self::assertSelectorTextContains('[role="note"]', 'A portal role');
        $crawler = $this->client->getCrawler();
        self::assertSame(['ROLE_CUSTOMER'], $this->included($crawler), 'Portal roles only.');
        self::assertCount(0, $crawler->filter(\sprintf('input[value="%s"]', Permissions::ROLES)));
        self::assertCount(1, $crawler->filter(\sprintf('input[value="%s"]', Permissions::record('pet', RecordAction::Read))));

        $this->submitPermissions('Create', ['new_role[name]' => 'PET_OWNER'], [Permissions::record('pet', RecordAction::Read), 'ROLE_CUSTOMER']);
        self::assertSame(RoleAudience::Portal, $this->roles()->audienceOf('ROLE_PET_OWNER'));
        self::assertSame(['ROLE_CUSTOMER'], $this->roles()->childRolesOf('ROLE_PET_OWNER'));
        self::assertArrayNotHasKey('ROLE_PET_OWNER', $this->roles()->roles());

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_CLERK');
        self::assertNotContains('ROLE_CUSTOMER', $this->included($crawler), 'A member\'s role includes no portal role.');
    }

    /**
     * @return list<string> the roles the page offers to include
     */
    private function included(Crawler $crawler): array
    {
        return $crawler->filter('.md-role-includes input:not([disabled])')->each(static fn ($input): string => (string) $input->attr('value'));
    }

    /**
     * Every permission that isn't an object's, a field's or a workflow's has its label, in each
     * language: the form would show its technical name otherwise.
     */
    public function testEveryAdministrationPermissionHasItsLabel(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        foreach ((new \ReflectionClass(Permissions::class))->getConstants() as $permission) {
            if (!\is_string($permission) || Permissions::SUPER_ADMIN_ROLE === $permission) {
                continue;
            }
            foreach (['en', 'it'] as $locale) {
                self::assertTrue($translator->getCatalogue($locale)->defines('admin.roles.permission.'.str_replace('.', '_', $permission)), $permission.' in '.$locale);
            }
        }
    }

    public function testNeedsThePermissionToManageRoles(): void
    {
        self::signIn($this->client, 'editor@example.com', [Permissions::ADMINISTER]);

        $this->client->request('GET', '/admin/roles');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Submits the form of the button, ticking exactly these permissions and included roles.
     *
     * @param array<string, string> $values
     * @param list<string>          $permissions
     */
    private function submitPermissions(string $button, array $values, array $permissions): void
    {
        $form = $this->client->getCrawler()->selectButton($button)->form($values);
        foreach ($form->all() as $field) {
            if ($field instanceof ChoiceFormField && 'checkbox' === $field->getType()) {
                \in_array($field->availableOptionValues()[0] ?? null, $permissions, true) ? $field->tick() : $field->untick();
            }
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/roles', 303);
        $this->client->followRedirect();
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }
}
