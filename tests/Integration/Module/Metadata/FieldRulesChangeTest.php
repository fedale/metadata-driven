<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Metadata;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Schema\Contract\SchemaSynchronizerInterface;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An existing field made required or unique, or no longer: its index built and dropped, and the
 * change refused while the records, the forms or what finds a record by it say otherwise.
 */
final class FieldRulesChangeTest extends KernelTestCase
{
    private MetadataManagerInterface $manager;
    private RecordManagerInterface $records;

    protected function setUp(): void
    {
        $this->manager = self::getContainer()->get(MetadataManagerInterface::class);
        $this->records = self::getContainer()->get(RecordManagerInterface::class);

        $this->manager->createObject('person', 'Person', 'People');
        $this->manager->createField('person', 'name', 'text', 'Name');
        $this->manager->createObject('pet', 'Pet', 'Pets');
        $this->manager->createField('pet', 'code', 'text', 'Code');
        $this->manager->createField('pet', 'kind', 'select', 'Kind', settings: ['options' => [['value' => 'dog', 'label' => 'Dog'], ['value' => 'cat', 'label' => 'Cat']]]);
        $this->manager->createField('pet', 'owner', 'relation', 'Owner', settings: ['target' => 'person']);
        $this->manager->createField('pet', 'friends', 'many_to_many', 'Friends', settings: ['target' => 'person']);
        $this->manager->createField('pet', 'secret', 'password', 'Secret');
        $this->manager->createField('pet', 'papers', 'file', 'Papers', settings: ['multiple' => true]);
        $this->manager->createField('pet', 'loud', 'formula', 'Loud', settings: ['expression' => '{code}', 'returns' => 'text']);
    }

    public function testUniqueBuildsItsIndexAndItsRemovalDropsIt(): void
    {
        $first = $this->pet(['code' => 'A']);
        $this->pet(['code' => 'B']);
        // Empty values never clash.
        $this->pet([]);
        $this->pet([]);

        $this->manager->changeFieldRules('pet', 'code', unique: true);
        self::assertTrue($this->field('code')->isUnique);
        self::assertFalse($this->field('code')->isRequired);
        self::assertContains('uniq_c_pet_code', $this->indexes());
        self::assertInStep();
        $this->assertInvalid(['code' => 'A'], ['code' => ['This value is already used.']]);

        $this->manager->changeFieldRules('pet', 'code', unique: false);
        self::assertFalse($this->field('code')->isUnique);
        self::assertNotContains('uniq_c_pet_code', $this->indexes());
        self::assertInStep();
        // The database lets it through too.
        $this->pet(['code' => 'A']);
        self::assertNotSame('', $first);
    }

    public function testARelationSwapsItsIndex(): void
    {
        self::assertContains('idx_c_pet_owner', $this->indexes());

        $this->manager->changeFieldRules('pet', 'owner', unique: true);
        self::assertContains('uniq_c_pet_owner', $this->indexes());
        self::assertNotContains('idx_c_pet_owner', $this->indexes());
        self::assertInStep();

        $this->manager->changeFieldRules('pet', 'owner', unique: false);
        self::assertContains('idx_c_pet_owner', $this->indexes());
        self::assertNotContains('uniq_c_pet_owner', $this->indexes());
        self::assertInStep();
    }

    public function testAnIndexMadeByHandStays(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('CREATE INDEX by_hand ON data.c_pet (code, kind)');

        $this->manager->changeFieldRules('pet', 'code', unique: true);
        $this->manager->changeFieldRules('pet', 'code', unique: false);

        self::assertContains('by_hand', $this->indexes());
    }

    public function testUniqueIsRefusedWhileRecordsShareAValueDeletedOnesIncluded(): void
    {
        $deleted = $this->pet(['code' => 'SECRET-CODE']);
        $this->pet(['code' => 'SECRET-CODE']);
        $this->records->delete('pet', $deleted);

        $message = $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', 'code', unique: true));
        self::assertSame('Field "code" cannot be unique: some records hold the same value, and the values of deleted records count too. Change them first.', $message);
        self::assertFalse($this->field('code')->isUnique);
        self::assertNotContains('uniq_c_pet_code', $this->indexes());
    }

    public function testRequiredIsRefusedWhileALiveRecordHasNoValue(): void
    {
        $empty = $this->pet([]);
        self::assertSame(
            'Field "code" cannot be required: some records have no value in it. Fill them in first.',
            $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', 'code', required: true)),
        );

        // Deleted, it no longer counts.
        $this->records->delete('pet', $empty);
        $this->pet(['code' => 'A']);
        $this->manager->changeFieldRules('pet', 'code', required: true);
        self::assertTrue($this->field('code')->isRequired);
        self::assertInStep();
        $this->assertInvalid(['code' => null], ['code' => ['This value is required.']]);

        $this->manager->changeFieldRules('pet', 'code', required: false);
        $this->pet([]);
    }

    public function testABlankTextIsNoValue(): void
    {
        $this->pet(['code' => 'A']);
        // As a table adopted with its rows may hold.
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE data.c_pet SET code = ' '");

        self::assertStringContainsString('no value in it', $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', 'code', required: true)));
    }

    public function testRequiredLooksOnlyAtTheRecordsTheFieldAppliesTo(): void
    {
        $this->manager->configureFieldCondition('pet', 'code', 'kind', ['dog']);
        $this->pet(['kind' => 'cat']);
        $this->pet([]);
        $dog = $this->pet(['kind' => 'dog']);
        self::assertStringContainsString('no value in it', $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', 'code', required: true)));

        $this->records->update($dog, new RecordInput('pet', ['kind' => 'dog', 'code' => 'D']));
        $this->manager->changeFieldRules('pet', 'code', required: true);
        self::assertTrue($this->field('code')->isRequired);
    }

    public function testRequiredLinksAndFilesAreLookedForInTheirTables(): void
    {
        $ada = $this->records->create(new RecordInput('person', ['name' => 'Ada']))->id;
        $pet = $this->pet(['friends' => []]);
        foreach (['friends', 'papers'] as $field) {
            self::assertStringContainsString('no value in it', $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', $field, required: true)));
        }

        $this->records->update($pet, new RecordInput('pet', ['friends' => [$ada]]));
        $this->manager->changeFieldRules('pet', 'friends', required: true);
        self::assertTrue($this->field('friends')->isRequired);
        self::assertInStep();
    }

    /**
     * @return iterable<string, array{string, bool|null, bool|null, string}>
     */
    public static function refusedRules(): iterable
    {
        yield 'a system field' => ['active', true, null, 'it can be neither required nor unique'];
        yield 'a computed field' => ['loud', true, null, 'it cannot be required'];
        yield 'a write-only field' => ['secret', null, true, 'write-only'];
        yield 'a many-to-many field' => ['friends', null, true, 'many-to-many'];
        yield 'a file field' => ['papers', null, true, 'which cannot be unique'];
        yield 'no such field' => ['nope', true, null, 'has no field "nope"'];
    }

    #[DataProvider('refusedRules')]
    public function testRefusesARuleTheFieldCannotHave(string $field, ?bool $required, ?bool $unique, string $message): void
    {
        self::assertStringContainsString($message, $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', $field, $required, $unique)));
    }

    public function testARestrictedFieldNeedsADefaultToBeRequired(): void
    {
        $this->manager->restrictField('pet', 'kind', FieldRestriction::Write);
        self::assertStringContainsString('it is restricted and has no default', $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', 'kind', required: true)));

        $this->manager->configureFieldSettings('pet', 'kind', ['default' => 'dog']);
        $this->manager->changeFieldRules('pet', 'kind', required: true);
        self::assertTrue($this->field('kind')->isRequired);
    }

    public function testAFormThatDoesNotAskForItKeepsItOptional(): void
    {
        $this->manager->saveForm('pet_card', "label: Pet card\nobject: pet\nfields: [kind]\n");
        self::assertSame(
            'Field "code" cannot be required, these forms do not ask for it: "pet_card", (root). List it in their "fields" first.',
            $this->assertRefused(fn () => $this->manager->changeFieldRules('pet', 'code', required: true)),
        );

        $this->manager->saveForm('pet_card', "label: Pet card\nobject: pet\nfields: [kind, code]\n");
        $this->manager->changeFieldRules('pet', 'code', required: true);
        self::assertTrue($this->field('code')->isRequired);
    }

    public function testAPortalsSignInFieldStaysUnique(): void
    {
        $this->manager->createField('person', 'email', 'email', 'Email', unique: true);
        $this->manager->createField('person', 'username', 'text', 'Username', unique: true);
        $objects = self::getContainer()->get(PortalObjects::class);
        $objects->enable('person', 'email', ['email', 'username']);

        self::assertStringContainsString(
            'must stay unique, one record is found by it: people sign in to the portal of "person" with it',
            $this->assertRefused(fn () => $this->manager->changeFieldRules('person', 'username', unique: false)),
        );
        // The email field signs in through the identities' own addresses.
        $this->manager->changeFieldRules('person', 'email', unique: false);

        $objects->enable('person', 'email');
        $this->manager->changeFieldRules('person', 'username', unique: false);
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('person')->field('username')->isUnique);
    }

    public function testTheConsoleChangesTheRules(): void
    {
        $rules = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('metadata:field:rules'));

        self::assertSame(0, $rules->execute(['object' => 'pet', 'field' => 'code', '--required' => true, '--unique' => true]));
        self::assertStringContainsString('Field "pet.code" is required and unique.', $rules->getDisplay());
        self::assertSame([true, true], [$this->field('code')->isRequired, $this->field('code')->isUnique]);

        self::assertSame(0, $rules->execute(['object' => 'pet', 'field' => 'code', '--no-required' => true]));
        self::assertSame([false, true], [$this->field('code')->isRequired, $this->field('code')->isUnique]);

        self::assertSame(2, $rules->execute(['object' => 'pet', 'field' => 'code']));
        self::assertSame(1, $rules->execute(['object' => 'pet', 'field' => 'loud', '--required' => true]));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function pet(array $values): string
    {
        return $this->records->create(new RecordInput('pet', $values))->id;
    }

    private function field(string $name): FieldDefinitionDto
    {
        return self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->field($name);
    }

    /**
     * @return list<mixed>
     */
    private function indexes(): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT indexname FROM pg_indexes WHERE schemaname = 'data' AND tablename = 'c_pet'");
    }

    /**
     * The table matches the metadata: nothing to do, nothing left over.
     */
    private static function assertInStep(): void
    {
        $plan = self::getContainer()->get(SchemaSynchronizerInterface::class)->plan('pet');
        self::assertSame([], $plan->statements);
        self::assertSame([], $plan->skipped);
    }

    private function assertRefused(callable $change): string
    {
        try {
            $change();
        } catch (MetadataException $e) {
            return $e->getMessage();
        }
        self::fail('The change was not refused.');
    }

    /**
     * @param array<string, mixed>        $values
     * @param array<string, list<string>> $errors
     */
    private function assertInvalid(array $values, array $errors): void
    {
        try {
            $this->pet($values);
            self::fail('The write was not refused.');
        } catch (RecordValidationFailed $e) {
            self::assertSame($errors, array_map(static fn (array $messages): array => array_map(strval(...), $messages), $e->errors));
        }
    }
}
