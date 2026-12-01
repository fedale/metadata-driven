<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\FieldType;

use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The formula field type end to end: its generated column, computed by PostgreSQL however a row
 * is written; refused as input; checked against its object; made again when it changes; following
 * a rename; holding its fields from being archived.
 */
final class FormulaFieldTest extends KernelTestCase
{
    private MetadataManagerInterface $metadata;

    protected function setUp(): void
    {
        $this->metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $this->metadata->createObject('line', 'Line', 'Lines');
        $this->metadata->createField('line', 'product', 'text', 'Product');
        $this->metadata->createField('line', 'price', 'number', 'Price', settings: ['decimals' => 2]);
        $this->metadata->createField('line', 'quantity', 'number', 'Quantity');
        $this->metadata->createField('line', 'shipped_on', 'date', 'Shipped on');
    }

    public function testAFormulaIsComputedByPostgresqlWhoeverWritesTheRow(): void
    {
        $this->metadata->createField('line', 'amount', 'formula', 'Amount', settings: ['expression' => '{price} * {quantity}', 'returns' => 'number', 'decimals' => 2]);
        $this->metadata->createField('line', 'title', 'formula', 'Title', settings: ['expression' => 'upper({product}) & " ×" & text({quantity})', 'returns' => 'text']);
        $this->metadata->createField('line', 'shipped', 'formula', 'Shipped', settings: ['expression' => 'not is_empty({shipped_on})', 'returns' => 'boolean']);

        $records = self::getContainer()->get(RecordManagerInterface::class);
        $line = $records->create(new RecordInput('line', ['product' => 'Tea', 'price' => '2.50', 'quantity' => 4]));
        self::assertSame('10.00', $line->get('amount'));
        self::assertSame('TEA ×4', $line->get('title'));
        self::assertFalse($line->get('shipped'));

        $line = $records->update($line->id, new RecordInput('line', ['quantity' => 5, 'shipped_on' => '2026-12-01']));
        self::assertSame('12.50', $line->get('amount'));
        self::assertTrue($line->get('shipped'));

        // Written by hand: PostgreSQL computes it all the same.
        $connection = self::getContainer()->get(Connection::class);
        $table = self::getContainer()->get(CurrentWorkspace::class)->dataSchema().'.c_line';
        $connection->executeStatement(\sprintf('UPDATE %s SET quantity = 2 WHERE id = ?', $table), [$line->id]);
        self::assertSame('5.00', self::getContainer()->get(RecordFinderInterface::class)->find('line', $line->id)?->get('amount'));
    }

    public function testAValueGivenForAFormulaIsRefused(): void
    {
        $this->metadata->createField('line', 'amount', 'formula', 'Amount', settings: ['expression' => '{price} * {quantity}']);

        try {
            self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('line', ['product' => 'Tea', 'amount' => '99']));
            self::fail('A value for a formula was written.');
        } catch (RecordValidationFailed $e) {
            self::assertSame(['amount'], array_keys($e->errors));
            self::assertSame('This field is computed: it cannot be written.', (string) $e->errors['amount'][0]);
        }
    }

    public function testTheFormulaIsCheckedAgainstItsObject(): void
    {
        $this->assertRefused(['expression' => '{prise} * 2'], 'Unknown field "prise" at 1:1.');
        $this->assertRefused(['expression' => '{product} * 2'], '"*" needs a number, not a text, at 1:1.');
        $this->assertRefused(['expression' => '{product}', 'returns' => 'number'], 'The formula gives a text, not a number: change its result.');
        $this->assertRefused(['expression' => '{price} *'], 'The formula ends too soon at 1:10.');
        $this->assertRefused(['expression' => '{price}'], 'is computed (nobody types it): it cannot be required', required: true);

        // A formula reads another one; not itself, even through it.
        $this->metadata->createField('line', 'net', 'formula', 'Net', settings: ['expression' => '{price} * {quantity}']);
        $this->metadata->createField('line', 'gross', 'formula', 'Gross', settings: ['expression' => 'round({net} * 1.22, 2)']);
        try {
            $this->metadata->configureFieldSettings('line', 'net', ['expression' => '{gross} / 1.22']);
            self::fail('A cycle was saved.');
        } catch (MetadataException $e) {
            self::assertStringContainsString('The formula reads itself: net → gross → net.', $e->getMessage());
        }
        $line = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('line', ['price' => '10', 'quantity' => 3]));
        self::assertSame('36.60', $line->get('gross'));
    }

    public function testAChangedFormulaRecomputesEveryRowAndARenameFollows(): void
    {
        $this->metadata->createField('line', 'amount', 'formula', 'Amount', settings: ['expression' => '{price} * {quantity}']);
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $line = $records->create(new RecordInput('line', ['price' => '2', 'quantity' => 3]));

        $this->metadata->configureFieldSettings('line', 'amount', ['expression' => '{price} * {quantity} + 1', 'decimals' => 0]);
        self::assertSame('7', self::getContainer()->get(RecordFinderInterface::class)->find('line', $line->id)?->get('amount'));

        $rewritten = $this->metadata->renameField('line', 'quantity', 'qty');
        self::assertContains('formula "amount"', array_map(strval(...), $rewritten));
        self::assertSame('{price} * {qty} + 1', self::getContainer()->get(\App\Module\Metadata\Contract\MetadataRegistryInterface::class)->getObject('line')->field('amount')->settings['expression']);
        $line = $records->update($line->id, new RecordInput('line', ['qty' => 4]));
        self::assertSame('9', $line->get('amount'));
    }

    public function testAFieldAFormulaReadsCannotBeArchived(): void
    {
        $this->metadata->createField('line', 'amount', 'formula', 'Amount', settings: ['expression' => '{price} * {quantity}']);

        try {
            $this->metadata->archiveField('line', 'price');
            self::fail('Archived.');
        } catch (MetadataException $e) {
            self::assertStringContainsString('formula "amount" reads it', $e->getMessage());
        }

        // The formula itself can be, and comes back.
        $this->metadata->archiveField('line', 'amount');
        $this->metadata->restoreField('line', 'amount');
        $line = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('line', ['price' => '1', 'quantity' => 2]));
        self::assertSame('2.00', $line->get('amount'));
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function assertRefused(array $settings, string $message, bool $required = false): void
    {
        try {
            $this->metadata->createField('line', 'bad', 'formula', 'Bad', required: $required, settings: $settings);
            self::fail('Created: '.json_encode($settings));
        } catch (MetadataException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
