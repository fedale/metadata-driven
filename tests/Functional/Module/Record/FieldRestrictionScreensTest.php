<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The record screens as a user with and without a restricted field's permissions (phase 2 of
 * docs/internal/field-permissions-plan.md): a field they may not read is in no column, export
 * or control, and a grid view naming it still opens; one they may not write is shown disabled
 * and kept as it is.
 *
 * Employees with a salary restricted for reading, a yearly cost computed from it, and a bonus
 * restricted for writing.
 */
final class FieldRestrictionScreensTest extends WebTestCase
{
    use SignsIn;

    private const string PAY_VIEW = <<<'YAML'
        columns:
          - name
          - salary
          - { name: tag, label: Tag, template: '{name} {salary}' }
          - bonus
        sort: { salary: desc }
        YAML;

    private KernelBrowser $client;

    private RecordOutput $ada;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'bonus', 'number', 'Bonus');
        $metadata->createField('employee', 'yearly', 'formula', 'Yearly cost', settings: ['expression' => '{salary} * 12', 'returns' => 'number']);
        $metadata->saveView('employee', ViewKind::Grid, 'pay', self::PAY_VIEW);
        $this->ada = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('employee', ['name' => 'Ada', 'salary' => 3123, 'bonus' => 456]));
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);
        $metadata->restrictField('employee', 'bonus', FieldRestriction::Write);
    }

    public function testTheGridsAndTheExportLeaveOutWhatTheUserMayNotRead(): void
    {
        $this->signInAsClerk();

        // The view (the default one, the first) names the salary, joins it in a virtual column
        // and sorts on it: it opens without them.
        $this->client->request('GET', '/o/employee');
        self::assertResponseIsSuccessful();
        self::assertSame(['name', 'bonus', 'active', 'listed', 'visible'], $this->columns());
        self::assertStringNotContainsString('3123', (string) $this->client->getResponse()->getContent());
        // Asked for in the address, a sort or a filter on it is ignored, not a failure.
        $this->client->request('GET', '/o/employee', ['sort' => '-salary', 'fedaleForm' => ['salary' => '3123']]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/o/employee/export', ['format' => 'csv']);
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('Ada', $csv);
        self::assertStringNotContainsString('3123', $csv);
        self::assertStringNotContainsString('Salary', $csv);
    }

    public function testWhoHoldsTheReadPermissionSeesTheColumns(): void
    {
        self::signIn($this->client, 'payroll@example.com', [
            Permissions::record('employee', RecordAction::Read),
            Permissions::field('employee', 'salary', FieldAction::Read),
        ]);

        $this->client->request('GET', '/o/employee');
        self::assertResponseIsSuccessful();
        self::assertSame(['name', 'salary', 'tag', 'bonus', 'active', 'listed', 'visible'], $this->columns());
    }

    public function testTheFormHidesWhatTheUserMayNotReadAndDisablesWhatTheyMayNotWrite(): void
    {
        $this->signInAsClerk();

        $this->client->request('GET', \sprintf('/o/employee/%s/edit', $this->ada->id));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[name="record[salary]"]');
        self::assertSelectorNotExists('[name="record[yearly]"]');
        self::assertSelectorExists('input[name="record[bonus]"][disabled]');
        self::assertStringNotContainsString('3123', (string) $this->client->getResponse()->getContent());

        $this->client->submitForm('Save', ['record[name]' => 'Ada L.']);
        self::assertResponseRedirects('/o/employee', 303);
        $ada = $this->employee($this->ada->id);
        self::assertSame('Ada L.', $ada->get('name'));
        self::assertEquals(3123, $ada->get('salary'), 'Kept: the form never had it.');
        self::assertEquals(456, $ada->get('bonus'), 'Kept: its control is not submitted.');

        $this->client->request('GET', '/o/employee/new');
        self::assertSelectorExists('input[name="record[bonus]"][disabled]');
        $this->client->submitForm('Save', ['record[name]' => 'Carla']);
        self::assertResponseRedirects('/o/employee', 303);
    }

    public function testWhoHoldsTheWritePermissionWritesTheField(): void
    {
        self::signIn($this->client, 'manager@example.com', [
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('employee', RecordAction::Update),
            Permissions::field('employee', 'bonus', FieldAction::Write),
        ]);

        $this->client->request('GET', \sprintf('/o/employee/%s/edit', $this->ada->id));
        self::assertSelectorExists('input[name="record[bonus]"]:not([disabled])');
        $this->client->submitForm('Save', ['record[bonus]' => '789']);
        self::assertResponseRedirects('/o/employee', 303);
        self::assertEquals(789, $this->employee($this->ada->id)->get('bonus'));
    }

    private function signInAsClerk(): void
    {
        self::signIn($this->client, 'clerk@example.com', [
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('employee', RecordAction::Create),
            Permissions::record('employee', RecordAction::Update),
        ]);
    }

    /**
     * @return list<string|null> the keys of the grid's columns, the actions left out
     */
    private function columns(): array
    {
        $keys = $this->client->getCrawler()
            ->filter('table[data-gv="record_employee"] thead.gv-thead-columns th[data-col-key]')
            ->each(static fn ($th): ?string => $th->attr('data-col-key'));

        return array_values(array_filter($keys, static fn (?string $key): bool => null !== $key && !str_starts_with($key, 'column_')));
    }

    /**
     * The record as stored: read with no one signed in (the client's user would be).
     */
    private function employee(string $id): RecordOutput
    {
        self::getContainer()->get('security.token_storage')->setToken(null);

        return self::getContainer()->get(RecordFinderInterface::class)->find('employee', $id) ?? self::fail('No such employee.');
    }
}
