<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Restricting a field from its page in the admin, its permissions on the roles page, and the
 * console's metadata:field:restrict (phase 2 of docs/internal/field-permissions-plan.md).
 */
final class FieldRestrictionAdminTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'yearly', 'formula', 'Yearly cost', settings: ['expression' => '{salary} * 12', 'returns' => 'number']);
        self::signInAsSuperAdmin($this->client);
    }

    public function testRestrictsAFieldFromItsPage(): void
    {
        $this->client->request('GET', '/admin/objects/employee/fields/salary');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Whoever reads Employees');
        self::assertSelectorTextContains('main', 'Whoever creates or changes Employees');

        $this->client->submitForm('Save restriction', ['restriction[restriction]' => 'read']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Restriction saved.');
        self::assertSame(FieldRestriction::Read, $this->registry()->getObject('employee')->field('salary')->restriction);
        self::assertSelectorTextContains('main', 'No role gives it yet');

        // A role giving it is named.
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_PAYROLL', null, [Permissions::field('employee', 'salary', FieldAction::Read), Permissions::field('employee', 'salary', FieldAction::Write)]);
        $this->client->request('GET', '/admin/objects/employee/fields/salary');
        self::assertSelectorTextContains('main', 'The roles giving it: ROLE_PAYROLL');

        // What is computed from it says so.
        $this->client->request('GET', '/admin/objects/employee/fields/yearly');
        self::assertSelectorTextContains('main', 'Computed from employee.salary, restricted for reading');
        self::assertSelectorTextContains('main', 'Nobody: it is computed');

        // Refused, with its reason: a required field without a default.
        $this->client->request('GET', '/admin/objects/employee/fields/name');
        $this->client->submitForm('Save restriction', ['restriction[restriction]' => 'write']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'it is required: whoever may create records must fill it in');

        $this->client->request('GET', '/admin/objects/employee/fields/salary');
        $this->client->submitForm('Save restriction', ['restriction[restriction]' => '']);
        self::assertNull($this->registry()->getObject('employee')->field('salary')->restriction);
    }

    public function testTheRolesPageListsAFieldsPermissionsUnderItsObject(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('employee', 'salary', FieldRestriction::Read);

        $crawler = $this->client->request('GET', '/admin/roles/new');
        self::assertResponseIsSuccessful();
        $labels = [];
        $crawler->filter('input[name="new_role[permissions][]"]')->each(static function (Crawler $choice) use ($crawler, &$labels): void {
            $labels[(string) $choice->attr('value')] = trim($crawler->filter(\sprintf('label[for="%s"]', $choice->attr('id')))->text());
        });
        self::assertSame('Employees: Salary, read', $labels[Permissions::field('employee', 'salary', FieldAction::Read)] ?? null);
        self::assertSame('Employees: Salary, write', $labels[Permissions::field('employee', 'salary', FieldAction::Write)] ?? null);
    }

    public function testTheConsoleRestrictsAField(): void
    {
        $restrict = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('metadata:field:restrict'));

        self::assertSame(0, $restrict->execute(['object' => 'employee', 'field' => 'salary', 'restriction' => 'write']));
        self::assertStringContainsString('restricted for writing', $restrict->getDisplay());
        self::assertSame(FieldRestriction::Write, $this->registry()->getObject('employee')->field('salary')->restriction);

        self::assertSame(1, $restrict->execute(['object' => 'employee', 'field' => 'yearly', 'restriction' => 'write']));
        self::assertStringContainsString('nobody writes it', $restrict->getDisplay());
        self::assertSame(2, $restrict->execute(['object' => 'employee', 'field' => 'salary', 'restriction' => 'hidden']));

        self::assertSame(0, $restrict->execute(['object' => 'employee', 'field' => 'salary', 'restriction' => 'none']));
        self::assertNull($this->registry()->getObject('employee')->field('salary')->restriction);
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }
}
