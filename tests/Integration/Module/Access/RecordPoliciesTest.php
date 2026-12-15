<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Access;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\RecordRuleSchemaInterface;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\ValueType;
use App\Tests\Support\CreatesPetObject;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The record policies: stored with the parts of their action, giving the permission they
 * condition, and following their role, object and fields.
 */
final class RecordPoliciesTest extends KernelTestCase
{
    use CreatesPetObject;

    protected function setUp(): void
    {
        self::createPetObject(self::getContainer());
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        $this->roles()->createRole('ROLE_VET', null, []);
    }

    public function testSavesThePartsOfItsActionAndGivesThePermission(): void
    {
        $rule = RuleJson::decodeString('{"field":"species","op":"eq","value":"dog"}');
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Update, $rule, ['name', 'weight'], RuleJson::decodeString('{"field":"weight","op":"lt","value":80}'), ['vaccinated' => true, 'name' => Reference::variable('CURRENT_USER.email')]));
        // Create has no row to test yet: its item rule is dropped.
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Create, $rule, null));

        self::assertEquals(
            new RecordPolicy('ROLE_VET', 'pet', RecordAction::Update, $rule, ['name', 'weight'], RuleJson::decodeString('{"field":"weight","op":"lt","value":80}'), ['vaccinated' => true, 'name' => Reference::variable('CURRENT_USER.email')]),
            $this->policies()->find('ROLE_VET', 'pet', RecordAction::Update),
        );
        self::assertEquals(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Create), $this->policies()->find('ROLE_VET', 'pet', RecordAction::Create));
        self::assertSame([Permissions::record('pet', RecordAction::Create), Permissions::record('pet', RecordAction::Update)], $this->roles()->permissionsOf('ROLE_VET'));
        self::assertSame([RecordAction::Create, RecordAction::Update], array_map(static fn (RecordPolicy $policy): RecordAction => $policy->action, $this->policies()->ofRole('ROLE_VET')));

        $this->policies()->remove('ROLE_VET', 'pet', RecordAction::Update);
        self::assertNull($this->policies()->find('ROLE_VET', 'pet', RecordAction::Update));
        self::assertContains(Permissions::record('pet', RecordAction::Update), $this->roles()->permissionsOf('ROLE_VET'), 'Removing the conditions keeps the permission: allowed every row.');
    }

    public function testRefusesAnUnknownRoleOrObject(): void
    {
        foreach ([['ROLE_NOBODY', 'pet', 'There is no role "ROLE_NOBODY".'], ['ROLE_VET', 'unicorn', 'There is no object "unicorn".']] as [$role, $object, $message]) {
            try {
                $this->policies()->save(new RecordPolicy($role, $object, RecordAction::Read));
                self::fail('Refused.');
            } catch (\InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    public function testFollowsItsRoleAndItsPermission(): void
    {
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Read, fields: ['name']));
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Delete));

        $this->roles()->renameRole('ROLE_VET', 'ROLE_DOCTOR');
        self::assertNull($this->policies()->find('ROLE_VET', 'pet', RecordAction::Read));
        self::assertEquals(['name'], $this->policies()->find('ROLE_DOCTOR', 'pet', RecordAction::Read)?->fields);

        // The custom cell turned to deny: its conditions go with the permission.
        $this->roles()->setPermissions('ROLE_DOCTOR', [Permissions::record('pet', RecordAction::Read)]);
        self::assertNull($this->policies()->find('ROLE_DOCTOR', 'pet', RecordAction::Delete));
        self::assertNotNull($this->policies()->find('ROLE_DOCTOR', 'pet', RecordAction::Read));

        $this->roles()->deleteRole('ROLE_DOCTOR');
        self::assertSame([], $this->policies()->ofRole('ROLE_DOCTOR'));
    }

    public function testFollowsItsObjectAndItsFields(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $this->policies()->save(new RecordPolicy(
            'ROLE_VET',
            'pet',
            RecordAction::Update,
            RuleJson::decodeString('{"any":[{"field":"species","op":"eq","value":"dog"},{"field":"age","op":"gt","value":3}]}'),
            ['species', 'age', 'name'],
            RuleJson::decodeString('{"field":"age","op":"lt","value":30}'),
            ['age' => 1, 'name' => 'Rex'],
        ));

        $metadata->renameField('pet', 'age', 'years');
        $policy = $this->policies()->find('ROLE_VET', 'pet', RecordAction::Update);
        self::assertSame('{"any":[{"field":"species","op":"eq","value":"dog"},{"field":"years","op":"gt","value":3}]}', RuleJson::encodeString($policy->itemRule ?? self::fail('No rule.')));
        self::assertSame('{"field":"years","op":"lt","value":30}', RuleJson::encodeString($policy->validation ?? self::fail('No validation.')));
        self::assertSame(['species', 'years', 'name'], $policy->fields);
        self::assertSame(['years' => 1, 'name' => 'Rex'], $policy->presets);

        // Purged: out of the lists and presets; the rule keeps naming it, and fits no more.
        $metadata->archiveField('pet', 'species');
        $metadata->purgeField('pet', 'species');
        $policy = $this->policies()->find('ROLE_VET', 'pet', RecordAction::Update);
        self::assertSame(['years', 'name'], $policy?->fields);
        self::assertStringContainsString('"field":"species"', RuleJson::encodeString($policy->itemRule ?? self::fail('No rule.')));

        $metadata->renameObject('pet', 'animal');
        self::assertNotNull($this->policies()->find('ROLE_VET', 'animal', RecordAction::Update));
        $metadata->archiveObject('animal');
        $metadata->purgeObject('animal');
        self::assertSame([], $this->policies()->ofRole('ROLE_VET'));
    }

    public function testTypesTheFieldsOfAnObjectForRules(): void
    {
        $schema = self::getContainer()->get(RecordRuleSchemaInterface::class)->of(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet'));

        self::assertSame(ValueType::Text, $schema->fields['name']->type);
        self::assertSame(ValueType::Choice, $schema->fields['species']->type);
        self::assertSame(['dog' => 'Dog', 'cat' => 'Cat'], $schema->fields['species']->choices);
        self::assertSame(ValueType::Number, $schema->fields['weight']->type);
        self::assertSame(ValueType::Boolean, $schema->fields['vaccinated']->type);
        self::assertSame(ValueType::Date, $schema->fields['born_on']->type);
        self::assertSame(ValueType::Text, $schema->fields['owner_email']->type);
        self::assertSame(ValueType::Id, $schema->variables['CURRENT_USER']->type);
        self::assertSame(ValueType::List, $schema->variables['CURRENT_USER.roles']->type);
        self::assertArrayHasKey('TODAY', $schema->variables);
    }

    private function policies(): RecordPoliciesInterface
    {
        return self::getContainer()->get(RecordPoliciesInterface::class);
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }
}
