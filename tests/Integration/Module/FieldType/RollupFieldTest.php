<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\FieldType;

use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The rollup field type end to end: computed when a record is read from its related records (a
 * relation pointing here, or a many-to-many field), with conditions; checked against the
 * metadata; following renames; holding what it reads from being archived.
 */
final class RollupFieldTest extends KernelTestCase
{
    private MetadataManagerInterface $metadata;

    private RecordManagerInterface $records;

    protected function setUp(): void
    {
        $this->metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $this->records = self::getContainer()->get(RecordManagerInterface::class);
        $this->metadata->createObject('customer', 'Customer', 'Customers');
        $this->metadata->createField('customer', 'name', 'text', 'Name');
        $this->metadata->createObject('ticket', 'Ticket', 'Tickets');
        $this->metadata->createField('ticket', 'customer', 'relation', 'Customer', settings: ['target' => 'customer', 'inverseName' => 'tickets']);
        $this->metadata->createField('ticket', 'amount', 'number', 'Amount', settings: ['decimals' => 2]);
        $this->metadata->createField('ticket', 'status', 'select', 'Status', settings: ['options' => [['value' => 'open', 'label' => 'Open'], ['value' => 'closed', 'label' => 'Closed']]]);
        $this->metadata->createField('ticket', 'opened_on', 'date', 'Opened on');
    }

    public function testComputesFromTheRelatedRecordsWhenARecordIsRead(): void
    {
        $this->metadata->createField('customer', 'tickets_count', 'rollup', 'Tickets', settings: ['source' => 'ticket.customer']);
        $this->metadata->createField('customer', 'open_tickets', 'rollup', 'Open tickets', settings: ['source' => 'ticket.customer', 'where' => ['status = open']]);
        $this->metadata->createField('customer', 'total', 'rollup', 'Total', settings: ['source' => 'ticket.customer', 'function' => 'sum', 'field' => 'amount']);
        $this->metadata->createField('customer', 'average', 'rollup', 'Average', settings: ['source' => 'ticket.customer', 'function' => 'avg', 'field' => 'amount', 'decimals' => 1]);
        $this->metadata->createField('customer', 'first_ticket', 'rollup', 'First ticket', settings: ['source' => 'ticket.customer', 'function' => 'min', 'field' => 'opened_on', 'returns' => 'date']);
        $this->metadata->createField('customer', 'big_open', 'rollup', 'Big open', settings: ['source' => 'ticket.customer', 'function' => 'max', 'field' => 'amount', 'where' => ['status = open', 'amount > 5', 'opened_on is not empty']]);

        $acme = $this->records->create(new RecordInput('customer', ['name' => 'Acme']));
        self::assertSame([0, '0.00', null, null], [$acme->get('tickets_count'), $acme->get('total'), $acme->get('average'), $acme->get('first_ticket')]);

        $this->records->create(new RecordInput('ticket', ['customer' => $acme->id, 'amount' => '10', 'status' => 'open', 'opened_on' => '2026-03-12']));
        $this->records->create(new RecordInput('ticket', ['customer' => $acme->id, 'amount' => '4.50', 'status' => 'open', 'opened_on' => '2026-01-05']));
        $closed = $this->records->create(new RecordInput('ticket', ['customer' => $acme->id, 'amount' => '20', 'status' => 'closed']));
        // Another customer's: not counted.
        $other = $this->records->create(new RecordInput('customer', ['name' => 'Other']));
        $this->records->create(new RecordInput('ticket', ['customer' => $other->id, 'amount' => '99', 'status' => 'open']));

        $acme = $this->find($acme->id);
        self::assertSame(3, $acme->get('tickets_count'));
        self::assertSame(2, $acme->get('open_tickets'));
        self::assertSame('34.50', $acme->get('total'));
        self::assertSame('11.5', $acme->get('average'));
        $first = $acme->get('first_ticket');
        self::assertInstanceOf(\DateTimeInterface::class, $first);
        self::assertSame('2026-01-05', $first->format('Y-m-d'));
        self::assertSame('10.00', $acme->get('big_open'));

        // A deleted ticket is not one of its tickets any more.
        $this->records->delete('ticket', $closed->id);
        $acme = $this->find($acme->id);
        self::assertSame([2, '14.50'], [$acme->get('tickets_count'), $acme->get('total')]);
    }

    public function testComputesFromTheRecordsAManyToManyFieldLinks(): void
    {
        $this->metadata->createObject('tag', 'Tag', 'Tags');
        $this->metadata->createField('tag', 'weight', 'number', 'Weight');
        $this->metadata->createField('customer', 'tags', 'many_to_many', 'Tags', settings: ['target' => 'tag']);
        $this->metadata->createField('customer', 'weight', 'rollup', 'Weight', settings: ['source' => 'tags', 'function' => 'sum', 'field' => 'weight', 'decimals' => 0]);

        $heavy = $this->records->create(new RecordInput('tag', ['weight' => 5]));
        $light = $this->records->create(new RecordInput('tag', ['weight' => 2]));
        $acme = $this->records->create(new RecordInput('customer', ['name' => 'Acme', 'tags' => [$heavy->id, $light->id]]));

        self::assertSame('7', $this->find($acme->id)->get('weight'));
    }

    public function testARollupIsCheckedAgainstTheMetadataAndNeverWritten(): void
    {
        $this->assertRefused(['source' => 'invoice.customer'], 'There is no object "invoice".');
        $this->assertRefused(['source' => 'ticket.amount'], '"ticket.amount" is no relation pointing at "customer".');
        $this->assertRefused(['source' => 'name'], '"name" is no many-to-many field of "customer".');
        $this->assertRefused(['source' => 'ticket.customer', 'function' => 'sum'], 'A sum, an average, a least or a greatest reads a field');
        $this->assertRefused(['source' => 'ticket.customer', 'function' => 'sum', 'field' => 'status'], '"status" is neither a number nor a date');
        $this->assertRefused(['source' => 'ticket.customer', 'function' => 'max', 'field' => 'opened_on'], '"opened_on" is a date: only its least or greatest, as a date');
        $this->assertRefused(['source' => 'ticket.customer', 'where' => ['status = pending']], 'Condition #1: "pending" is no value of "status".');
        $this->assertRefused(['source' => 'ticket.customer', 'where' => ['colour = red']], 'Condition #1: "ticket" has no field "colour" a condition can test.');
        $this->assertRefused(['source' => 'ticket.customer', 'where' => ['status open']], 'Condition #1 is not "<field> <operator> <value>"');

        $this->metadata->createField('customer', 'tickets_count', 'rollup', 'Tickets', settings: ['source' => 'ticket.customer']);
        try {
            $this->records->create(new RecordInput('customer', ['name' => 'Acme', 'tickets_count' => 3]));
            self::fail('A value for a rollup was written.');
        } catch (RecordValidationFailed $e) {
            self::assertSame(['tickets_count'], array_keys($e->errors));
        }
    }

    public function testRenamesAreFollowedAndWhatItReadsIsKept(): void
    {
        $this->metadata->createField('customer', 'total', 'rollup', 'Total', settings: ['source' => 'ticket.customer', 'function' => 'sum', 'field' => 'amount', 'where' => ['status = open']]);

        foreach (['amount', 'status', 'customer'] as $field) {
            try {
                $this->metadata->archiveField('ticket', $field);
                self::fail('Archived ticket.'.$field);
            } catch (MetadataException $e) {
                self::assertStringContainsString('rollup "customer.total" reads it', $e->getMessage());
            }
        }

        $rewritten = array_map(strval(...), $this->metadata->renameField('ticket', 'amount', 'price'));
        self::assertContains('rollup "customer.total"', $rewritten);
        $this->metadata->renameField('ticket', 'status', 'state');
        $this->metadata->renameField('ticket', 'customer', 'client');
        $this->metadata->renameObject('ticket', 'issue');
        $settings = $this->registry()->getObject('customer')->field('total')->settings;
        self::assertSame(['issue.client', 'price', ['state = open']], [$settings['source'], $settings['field'], $settings['where']]);

        $acme = $this->records->create(new RecordInput('customer', ['name' => 'Acme']));
        $this->records->create(new RecordInput('issue', ['client' => $acme->id, 'price' => '3', 'state' => 'open']));
        self::assertSame('3.00', $this->find($acme->id)->get('total'));

        // The rollup itself goes, and with it what held the rest.
        $this->metadata->archiveField('customer', 'total');
        $this->metadata->purgeField('customer', 'total');
        $this->metadata->archiveField('issue', 'price');
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function assertRefused(array $settings, string $message): void
    {
        try {
            $this->metadata->createField('customer', 'bad', 'rollup', 'Bad', settings: $settings);
            self::fail('Created: '.json_encode($settings));
        } catch (MetadataException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    private function find(string $id): \App\Module\Record\Contract\Dto\RecordOutput
    {
        return self::getContainer()->get(RecordFinderInterface::class)->find('customer', $id) ?? throw new \LogicException('No such customer.');
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }
}
