<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\UI\Grid\ObjectGridSettings;
use App\Module\Record\UI\Grid\RecordGridDescriptors;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\SignsIn;
use Fedale\GridviewBundle\UiSettings\UiSettingsResolver;
use Fedale\SettingBundle\Contract\SettingStorageInterface;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Fedale\SettingBundle\Manager\SettingsManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * FrankenPHP's worker mode (docs/deployment.md): one kernel, its services kept, serves request
 * after request, the kernel resetting them in between (kernel.reset). Nothing one request worked
 * out for its reader, its workspace or its moment may reach the next.
 *
 * The client keeps one kernel (disableReboot()), so its requests run as a worker's do; the
 * services' own tests call the resetter the kernel calls between two requests.
 */
final class WorkerModeTest extends WebTestCase
{
    use CreatesWorkspaces;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    public function testTheHistoryShowsEachReaderWhatTheyMayRead(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $ada = $records->create(new RecordInput('employee', ['name' => 'Ada', 'salary' => 3123]));
        $records->update($ada->id, new RecordInput('employee', ['salary' => 4567]));
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);

        // First a reader of the salary...
        self::signIn($this->client, 'payroll@example.com', [Permissions::HISTORY, Permissions::record('employee', RecordAction::Read), Permissions::field('employee', 'salary', FieldAction::Read)]);
        $this->client->request('GET', '/admin/history');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'Salary');

        // ...then, on the same kernel, one who may not read it: the salary's update is not theirs.
        self::signIn($this->client, 'auditor@example.com', [Permissions::HISTORY, Permissions::record('employee', RecordAction::Read)]);
        $crawler = $this->client->request('GET', '/admin/history');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Salary', $crawler->filter('tbody')->text());
    }

    public function testTheSettingsOfTheGridsAreTheWorkspacesOwn(): void
    {
        $container = self::getContainer();
        $container->get(MetadataManagerInterface::class)->createObject('invoice', 'Invoice', 'Invoices');
        $invoice = $container->get(MetadataRegistryInterface::class)->getObject('invoice');
        $settings = $container->get(UiSettingsResolver::class);
        $settings->save(UiSettingsResolver::GLOBAL_SCOPE, ['page_size' => 30]);
        $settings->save('record_invoice', ['page_size' => 40], $container->get(RecordGridDescriptors::class)->describe($invoice));
        $objects = $container->get(ObjectGridSettings::class);
        self::assertSame(['page_size' => 30], $settings->values(UiSettingsResolver::GLOBAL_SCOPE));
        self::assertSame(['Invoices'], array_map(static fn (array $own): string => $own['object']->labelPlural, $objects->all()));

        // The next request is another workspace's, whose invoices have no settings.
        $acme = self::createWorkspace($container, 'acme', 'Acme');
        self::useWorkspace($container, $acme);
        $container->get('services_resetter')->reset();
        self::useWorkspace($container, $acme);
        $container->get(MetadataManagerInterface::class)->createObject('invoice', 'Invoice', 'Invoices');

        self::assertSame([], $settings->values(UiSettingsResolver::GLOBAL_SCOPE));
        self::assertSame([], $objects->all());
    }

    public function testASettingAnotherProcessChangedIsSeenOnTheNextRequest(): void
    {
        $container = self::getContainer();
        $switch = $container->get(McpSwitch::class);
        self::assertFalse($switch->enabled());

        // Another thread or container turns the MCP server on: the storage and the cache are shared.
        $other = new SettingsManager($container->get(SettingStorageInterface::class), $container->get(TenantProviderInterface::class), $container->get('fedale_setting.array_pool'));
        $other->set(McpSwitch::SETTING, true, type: 'bool');
        self::assertFalse($switch->enabled(), 'kept for the request');

        $container->get('services_resetter')->reset();
        self::assertTrue($switch->enabled());
    }
}
