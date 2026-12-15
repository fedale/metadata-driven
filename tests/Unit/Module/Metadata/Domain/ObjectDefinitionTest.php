<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Metadata\Domain;

use App\Module\Metadata\Contract\Dto\SystemColumn;
use App\Module\Metadata\Contract\Dto\SystemField;
use App\Module\Metadata\Domain\Exception\InvalidMetadataDefinition;
use App\Module\Metadata\Domain\Model\ObjectDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ObjectDefinitionTest extends TestCase
{
    public function testDerivesTableNameFromName(): void
    {
        $object = $this->createPet();

        self::assertSame('pet', $object->getName());
        self::assertSame('c_pet', $object->getTableName());
        self::assertTrue($object->isActive());
        self::assertFalse($object->isSystem());
    }

    public function testRejectsEmptyLabels(): void
    {
        $this->expectException(InvalidMetadataDefinition::class);

        new ObjectDefinition(Uuid::v7(), 'pet', '  ', 'Pets');
    }

    public function testAddsFieldsInPositionOrder(): void
    {
        $object = $this->createPet();
        $object->addField(Uuid::v7(), 'name', 'text', 'Name', true, false, []);
        $object->addField(Uuid::v7(), 'birth_date', 'date', 'Birth date', false, false, []);

        $fields = $object->getFields();
        // The system fields come first, at 0 to 2, and are listed last all the same.
        self::assertSame(['name', 'birth_date', 'active', 'listed', 'visible'], array_map(static fn ($field) => $field->getName(), $fields));
        self::assertSame([3, 4, 0, 1, 2], array_map(static fn ($field) => $field->getPosition(), $fields));
        self::assertSame('birth_date', $fields[1]->getColumnName());
    }

    public function testIsMadeWithTheSystemFields(): void
    {
        $fields = $this->createPet()->getFields();

        self::assertSame(SystemField::names(), array_map(static fn ($field) => $field->getName(), $fields));
        foreach ($fields as $field) {
            self::assertTrue($field->isSystem());
            self::assertSame('boolean', $field->getType());
            self::assertSame(['default' => true, 'display' => 'checkbox'], $field->getSettings());
            self::assertFalse($field->isRequired());
            self::assertFalse($field->isUnique());
        }
        self::assertSame('Active', $fields[0]->getLabel());
    }

    #[DataProvider('systemFields')]
    public function testRejectsSystemFieldNames(string $name): void
    {
        $this->expectException(InvalidMetadataDefinition::class);
        $this->expectExceptionMessage('reserved for a system field');

        $this->createPet()->addField(Uuid::v7(), $name, 'boolean', 'Mine', false, false, []);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function systemFields(): iterable
    {
        foreach (SystemField::names() as $name) {
            yield $name => [$name];
        }
    }

    public function testSystemFieldsAreNeitherRenamedNorArchived(): void
    {
        $object = $this->createPet();

        try {
            $object->renameField('active', 'enabled');
            self::fail('A system field was renamed.');
        } catch (InvalidMetadataDefinition $e) {
            self::assertStringContainsString('cannot be renamed', $e->getMessage());
        }

        $this->expectException(InvalidMetadataDefinition::class);
        $this->expectExceptionMessage('cannot be archived');

        $object->archiveField('visible');
    }

    public function testTakingOverASystemFieldGivesItItsLabelAndSettings(): void
    {
        $object = $this->createPet();
        $id = $object->getField('active')->getId();

        $field = $object->takeOverSystemField(SystemField::Active, 'Enabled', false, false, ['default' => true, 'display' => 'switch']);

        self::assertTrue($field->getId()->equals($id));
        self::assertTrue($field->isSystem());
        self::assertSame('Enabled', $field->getLabel());
        self::assertSame('switch', $field->getSettings()['display']);
        self::assertCount(3, $object->getFields());
    }

    public function testASystemFieldIsNeitherRequiredNorUnique(): void
    {
        $this->expectException(InvalidMetadataDefinition::class);
        $this->expectExceptionMessage('neither required nor unique');

        $this->createPet()->takeOverSystemField(SystemField::Listed, 'Listed', true, false, ['default' => true, 'display' => 'checkbox']);
    }

    public function testRejectsDuplicateFieldNames(): void
    {
        $object = $this->createPet();
        $object->addField(Uuid::v7(), 'name', 'text', 'Name', true, false, []);

        $this->expectException(InvalidMetadataDefinition::class);
        $this->expectExceptionMessage('already has a field named "name"');

        $object->addField(Uuid::v7(), 'name', 'text', 'Other name', false, false, []);
    }

    #[DataProvider('systemColumns')]
    public function testRejectsSystemColumnNames(string $name): void
    {
        $this->expectException(InvalidMetadataDefinition::class);
        $this->expectExceptionMessage('reserved');

        $this->createPet()->addField(Uuid::v7(), $name, 'number', 'System', false, false, []);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function systemColumns(): iterable
    {
        foreach (SystemColumn::names() as $name) {
            yield $name => [$name];
        }
    }

    public function testRejectsInvalidFieldNames(): void
    {
        $this->expectException(InvalidMetadataDefinition::class);

        $this->createPet()->addField(Uuid::v7(), 'Bad Name', 'text', 'Bad', false, false, []);
    }

    private function createPet(): ObjectDefinition
    {
        return new ObjectDefinition(Uuid::v7(), 'pet', 'Pet', 'Pets');
    }
}
