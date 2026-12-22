<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Portal;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Tests\Support\CreatesPortalCustomers;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
}
