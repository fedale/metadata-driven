<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Portal;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\CreatesPortalCustomers;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The back office's side of the portal: an object's portal settings, the Portal access card on
 * a record's page and its actions, the Portal access column of the grid; admin.portal only.
 */
final class PortalAdminControllerTest extends WebTestCase
{
    use CreatesPortalCustomers;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Stateless CSRF protection accepts same-origin requests.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
    }

    public function testMakesAnObjectAPortalObjectFromItsAdminPages(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::createCustomers(self::getContainer(), portal: false);

        $this->client->request('GET', '/admin/objects/customer/fields');
        $this->client->clickLink('Portal');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#object-page-title', 'Portal');
        $this->client->submitForm('Let its records sign in', ['portal_object[email_field]' => 'email']);
        self::assertResponseRedirects('/admin/objects/customer/portal', 303);
        self::assertSame('email', self::getContainer()->get(PortalObjects::class)->find('customer')?->emailField);

        $this->client->followRedirect();
        $this->client->submitForm('Turn off');
        self::assertNull(self::getContainer()->get(PortalObjects::class)->find('customer'));
    }

    public function testTheRecordsPageShowsTheCardWhoseActionsGiveAndTakeAccess(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::createCustomers(self::getContainer());
        $id = self::createCustomer(self::getContainer(), 'Mario Rossi', 'mario@example.com');

        $this->client->request('GET', '/o/customer/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('turbo-frame#record-panel-portal[src="/admin/portal/records/customer/%s"]', $id));

        $this->client->request('GET', '/admin/portal/records/customer/'.$id);
        self::assertSelectorTextContains('turbo-frame#record-panel-portal', 'This record has no access to the portal.');
        $this->client->submitForm('Give access');
        self::assertResponseRedirects('/admin/portal/records/customer/'.$id, 303);
        self::assertEmailCount(1);
        $this->client->followRedirect();
        self::assertSelectorTextContains('turbo-frame#record-panel-portal .md-flash--success', 'Access given');
        self::assertSelectorTextContains('turbo-frame#record-panel-portal', 'Invited');

        $this->client->submitForm('Deactivate');
        $this->client->followRedirect();
        self::assertSame(PortalIdentityStatus::Deactivated, self::getContainer()->get(PortalAccess::class)->ofRecord('customer', $id)?->status());
        self::assertSelectorTextContains('turbo-frame#record-panel-portal', 'Deactivated');

        $this->client->submitForm('Remove access');
        $this->client->followRedirect();
        self::assertNull(self::getContainer()->get(PortalAccess::class)->ofRecord('customer', $id));
    }

    public function testTheGridShowsThePortalAccessOfEachRecord(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::createCustomers(self::getContainer());
        $container = self::getContainer();
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Mario Rossi', 'mario@example.com'));
        self::createCustomer($container, 'Bea Bianchi', 'bea@example.com');

        $this->client->request('GET', '/o/customer');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table[data-gv] thead', 'Portal access');
        self::assertSelectorTextContains('table[data-gv] tbody', 'Invited');
        self::assertSelectorTextContains('table[data-gv] tbody', 'No access');
    }

    public function testNothingOfThePortalWithoutItsPermission(): void
    {
        // The object first: signIn() syncs its permissions before assigning them.
        self::createCustomers(self::getContainer());
        self::signIn($this->client, 'clerk@example.com', [
            Permissions::ADMINISTER,
            Permissions::record('customer', RecordAction::Read),
            Permissions::record('customer', RecordAction::Update),
        ]);
        $id = self::createCustomer(self::getContainer(), 'Mario Rossi', 'mario@example.com');

        $this->client->request('GET', '/o/customer/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('turbo-frame#record-panel-portal');
        $this->client->request('GET', '/o/customer');
        self::assertSelectorTextNotContains('table[data-gv] thead', 'Portal access');
        $this->client->request('GET', '/admin/objects/customer/fields');
        self::assertSelectorNotExists('a[href="/admin/objects/customer/portal"]');

        $this->client->request('GET', '/admin/objects/customer/portal');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/portal/records/customer/'.$id);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/portal/records/customer/'.$id.'/give');
        self::assertResponseStatusCodeSame(403);
        self::assertNull(self::getContainer()->get(PortalAccess::class)->ofRecord('customer', $id));
    }

    /**
     * admin.portal and the object readable are not enough: a read policy leaving the record out
     * leaves its card and its actions out too, not found as the record's page is.
     */
    public function testNothingOfARecordOutOfTheMembersReadScope(): void
    {
        $container = self::getContainer();
        self::createCustomers($container);
        $mario = self::createCustomer($container, 'Mario Rossi', 'mario@example.com');
        $bea = self::createCustomer($container, 'Bea Bianchi', 'bea@example.com');
        $beaAccess = $container->get(PortalAccess::class)->give('customer', $bea);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_MARIO', null, [Permissions::PORTAL]);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_MARIO', 'customer', RecordAction::Read, RuleJson::decodeString('{"field":"name","op":"starts_with","value":"Mario"}')));
        self::signIn($this->client, 'clerk@example.com', ['ROLE_MARIO']);

        $this->client->request('GET', '/admin/portal/records/customer/'.$mario);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/admin/portal/records/customer/'.$bea);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/admin/portal/records/customer/'.$bea.'/give');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/admin/portal/identities/'.$beaAccess->id->toRfc4122().'/deactivate');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(PortalIdentityStatus::Invited, self::getContainer()->get(PortalAccess::class)->ofRecord('customer', $bea)?->status());
    }

    /**
     * The card shows the record's address: with its email field hidden from the member, the card
     * is not found either.
     */
    public function testNothingOfARecordWhoseEmailTheMemberMayNotRead(): void
    {
        $container = self::getContainer();
        self::createCustomers($container);
        $id = self::createCustomer($container, 'Mario Rossi', 'mario@example.com');
        $container->get(MetadataManagerInterface::class)->restrictField('customer', 'email', FieldRestriction::Read);
        self::signIn($this->client, 'clerk@example.com', [Permissions::PORTAL, Permissions::record('customer', RecordAction::Read)]);

        $this->client->request('GET', '/admin/portal/records/customer/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testGivesAccessWithAPasswordTypedThenSetsAnother(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::createCustomers(self::getContainer());
        $id = self::createCustomer(self::getContainer(), 'Mario Rossi', 'mario@example.com');

        $crawler = $this->client->request('GET', '/admin/portal/records/customer/'.$id);
        self::assertSelectorExists('[data-controller="password-generator"] input[name="password"]');
        $form = $crawler->selectButton('Give access')->form(['mode' => 'password', 'password' => 'short']);
        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorTextContains('turbo-frame#record-panel-portal .md-flash--error', 'at least 12 characters');
        self::assertNull(self::getContainer()->get(PortalAccess::class)->ofRecord('customer', $id));

        $crawler = $this->client->request('GET', '/admin/portal/records/customer/'.$id);
        $this->client->submit($crawler->selectButton('Give access')->form(['mode' => 'password', 'password' => 'a password given']));
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('turbo-frame#record-panel-portal', 'Active');
        self::assertSelectorTextContains('turbo-frame#record-panel-portal', 'to change at the next sign-in');
        $identity = self::getContainer()->get(PortalAccess::class)->ofRecord('customer', $id);
        self::assertTrue($identity?->isPasswordChangeRequired());

        $this->client->submitForm('Save the password', ['password' => 'another password given']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('turbo-frame#record-panel-portal .md-flash--success', 'Password saved');
    }

    public function testChoosesTheFieldsItsPeopleSignInWith(): void
    {
        self::signInAsSuperAdmin($this->client);
        $container = self::getContainer();
        self::createCustomers($container, portal: false);
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('customer', 'username', 'text', 'Username', isUnique: true));

        $crawler = $this->client->request('GET', '/admin/objects/customer/portal');
        // The name is not unique: not offered.
        self::assertSelectorNotExists('input[name="portal_object[login_fields][]"][value="name"]');
        $this->client->submit($crawler->selectButton('Let its records sign in')->form([
            'portal_object[email_field]' => 'email',
            'portal_object[login_fields]' => ['email', 'username'],
        ]));
        self::assertResponseRedirects('/admin/objects/customer/portal', 303);
        self::assertSame(['email', 'username'], $container->get(PortalObjects::class)->find('customer')?->signInFields());
        $this->client->followRedirect();
        self::assertSelectorExists('a[href="http://localhost/portal/customer/login"]');
    }

    public function testChoosesTheDefaultRoleAndTheRolesOfAnAccess(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::createCustomers(self::getContainer());
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_CUSTOMER', null, [], RoleAudience::Portal);
        $roles->createRole('ROLE_GOLD', null, [], RoleAudience::Portal);
        $roles->createRole('ROLE_CLERK', null, []);
        $id = self::createCustomer(self::getContainer(), 'Mario Rossi', 'mario@example.com');

        $crawler = $this->client->request('GET', '/admin/objects/customer/portal');
        $offered = $crawler->filter('select[name="portal_object[default_role]"] option')->each(static fn ($option): string => (string) $option->attr('value'));
        self::assertSame(['', 'ROLE_CUSTOMER', 'ROLE_GOLD'], $offered, 'Portal roles only.');
        $this->client->submitForm('Save', ['portal_object[email_field]' => 'email', 'portal_object[default_role]' => 'ROLE_CUSTOMER']);
        self::assertResponseRedirects('/admin/objects/customer/portal', 303);
        self::assertSame('ROLE_CUSTOMER', self::getContainer()->get(PortalObjects::class)->find('customer')?->defaultRole);

        $this->client->request('GET', '/admin/portal/records/customer/'.$id);
        $this->client->submitForm('Give access');
        $access = self::getContainer()->get(PortalAccess::class);
        $identity = $access->ofRecord('customer', $id);
        self::assertNotNull($identity);
        self::assertSame(['ROLE_CUSTOMER'], self::portalRoles($identity));

        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('turbo-frame#record-panel-portal input[name="roles[]"][value="ROLE_CUSTOMER"][checked]');
        self::assertCount(0, $crawler->filter('input[name="roles[]"][value="ROLE_CLERK"]'));
        $this->postRoles($crawler, ['ROLE_GOLD']);
        self::assertResponseRedirects('/admin/portal/records/customer/'.$id, 303);
        self::assertSame(['ROLE_GOLD'], self::portalRoles($identity));

        // A member's role posted by hand is never given: the member may grant it, but it is no portal role.
        $this->postRoles($this->client->request('GET', '/admin/portal/records/customer/'.$id), ['ROLE_GOLD', 'ROLE_CLERK']);
        self::assertSame(['ROLE_GOLD'], self::portalRoles($identity));
    }

    public function testARoleTheMemberMayNotGrantKeepsItsState(): void
    {
        self::createCustomers(self::getContainer());
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        $roles->createRole('ROLE_CUSTOMER', null, [Permissions::record('customer', RecordAction::Read)], RoleAudience::Portal);
        $roles->createRole('ROLE_GOLD', null, [Permissions::record('customer', RecordAction::Update)], RoleAudience::Portal);
        self::signIn($this->client, 'clerk@example.com', [
            Permissions::PORTAL,
            Permissions::record('customer', RecordAction::Read),
        ]);
        $id = self::createCustomer(self::getContainer(), 'Mario Rossi', 'mario@example.com');
        $access = self::getContainer()->get(PortalAccess::class);
        $identity = $access->give('customer', $id, 'a portal passphrase');
        $access->setRoles($identity, ['ROLE_GOLD']);

        $crawler = $this->client->request('GET', '/admin/portal/records/customer/'.$id);
        self::assertSelectorExists('input[name="roles[]"][value="ROLE_GOLD"][disabled]');
        // As a browser posts it: ROLE_GOLD, disabled, not sent.
        $this->postRoles($crawler, ['ROLE_CUSTOMER']);

        self::assertEqualsCanonicalizing(['ROLE_CUSTOMER', 'ROLE_GOLD'], self::portalRoles($identity), 'ROLE_GOLD, not grantable, stays held.');
    }

    /**
     * The card's roles form, posted with these roles ticked.
     *
     * @param list<string> $roles
     */
    private function postRoles(Crawler $card, array $roles): void
    {
        $form = $card->filter('form.md-portal-access__roles');
        $this->client->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name="_token"]')->attr('value'), 'roles' => $roles]);
    }

    /**
     * @return list<string>
     */
    private static function portalRoles(PortalIdentity $identity): array
    {
        return self::getContainer()->get(PortalAccess::class)->rolesOf($identity);
    }
}
