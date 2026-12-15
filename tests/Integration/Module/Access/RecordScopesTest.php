<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Access;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\Policy\RecordScope;
use App\Module\Access\Contract\Policy\RecordScopeInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\RuleJson;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\CreatesPetObject;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * What an action reaches for whoever acts, from the record policies of their roles: any role
 * allowing a row is enough, and the fields are the union of the roles' lists.
 */
final class RecordScopesTest extends KernelTestCase
{
    use CreatesPetObject;

    private const string DOGS = '{"field":"species","op":"eq","value":"dog"}';
    private const string LIGHT = '{"field":"weight","op":"lt","value":10}';

    protected function setUp(): void
    {
        self::createPetObject(self::getContainer());
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        foreach (['ROLE_VET', 'ROLE_GROOMER', 'ROLE_CLERK'] as $role) {
            $this->roles()->createRole($role, null, []);
        }
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Read, RuleJson::decodeString(self::DOGS), ['name', 'species']));
        $this->policies()->save(new RecordPolicy('ROLE_GROOMER', 'pet', RecordAction::Read, RuleJson::decodeString(self::LIGHT), ['name', 'weight']));
        $this->roles()->setPermissions('ROLE_CLERK', [Permissions::record('pet', RecordAction::Read)]);
    }

    public function testWithoutThePermissionNoRow(): void
    {
        $this->actAs([]);

        self::assertEquals(RecordScope::none(), $this->scopes()->of('pet', RecordAction::Read));
        self::assertFalse($this->scopes()->of('pet', RecordAction::Read)->allowsField('name'));
    }

    public function testOneRoleGivesItsRuleAndItsFields(): void
    {
        $this->actAs(['ROLE_VET']);

        $scope = $this->scopes()->of('pet', RecordAction::Read);
        self::assertEquals(RecordScope::rows(RuleJson::decodeString(self::DOGS), ['name', 'species'], [$this->vet()]), $scope);
        self::assertFalse($scope->isUnrestricted());
        self::assertTrue($scope->allowsField('species'));
        self::assertFalse($scope->allowsField('weight'));
        self::assertEquals(RecordScope::none(), $this->scopes()->of('pet', RecordAction::Update), 'A policy conditions its own action only.');
    }

    public function testAnyRoleIsEnoughAndTheirFieldsAddUp(): void
    {
        $this->actAs(['ROLE_VET', 'ROLE_GROOMER']);

        // In the order of the roles' names.
        self::assertEquals(
            RecordScope::rows(Group::any([RuleJson::decodeString(self::LIGHT), RuleJson::decodeString(self::DOGS)]), ['name', 'weight', 'species'], [$this->groomer(), $this->vet()]),
            $this->scopes()->of('pet', RecordAction::Read),
        );
    }

    public function testARoleWithNoConditionOpensEveryRow(): void
    {
        $this->actAs(['ROLE_VET', 'ROLE_CLERK']);

        $scope = $this->scopes()->of('pet', RecordAction::Read);
        self::assertEquals(RecordScope::all(null, [new RecordPolicy('ROLE_CLERK', 'pet', RecordAction::Read), $this->vet()]), $scope);
        self::assertTrue($scope->isUnrestricted());
        self::assertFalse($scope->conditionsWrites(), 'A role with no condition at all lets every write through.');
    }

    public function testThroughAnotherRoleTheSameConditionsApply(): void
    {
        $this->roles()->createRole('ROLE_CHIEF', null, []);
        $this->roles()->setChildRoles('ROLE_CHIEF', ['ROLE_VET']);
        $this->actAs(['ROLE_CHIEF']);

        self::assertEquals(RecordScope::rows(RuleJson::decodeString(self::DOGS), ['name', 'species'], [$this->vet()]), $this->scopes()->of('pet', RecordAction::Read));
    }

    public function testThePermissionGivenDirectlyOrTheSuperAdminSkipsThePolicies(): void
    {
        $this->actAs(['ROLE_VET', Permissions::record('pet', RecordAction::Read)]);
        self::assertEquals(RecordScope::all(), $this->scopes()->of('pet', RecordAction::Read));

        $this->actAs([Permissions::SUPER_ADMIN_ROLE], 'root@example.com');
        self::assertEquals(RecordScope::all(), $this->scopes()->of('pet', RecordAction::Read));
    }

    public function testARoleActedAsHasItsOwnScope(): void
    {
        self::assertEquals(RecordScope::rows(RuleJson::decodeString(self::DOGS), ['name', 'species'], [$this->vet()]), $this->scopes()->ofRole('ROLE_VET', 'pet', RecordAction::Read));
        self::assertEquals(RecordScope::all(null, [new RecordPolicy('ROLE_CLERK', 'pet', RecordAction::Read)]), $this->scopes()->ofRole('ROLE_CLERK', 'pet', RecordAction::Read));
        self::assertEquals(RecordScope::none(), $this->scopes()->ofRole('ROLE_VET', 'pet', RecordAction::Delete));
        self::assertEquals(RecordScope::none(), $this->scopes()->ofRole('ROLE_NOBODY', 'pet', RecordAction::Read));
    }

    /**
     * @param list<string> $items
     */
    private function actAs(array $items, string $email = 'bruno@example.com'): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser($email, 'correct horse battery staple', 'Bruno', 'Munari');
        foreach ($items as $item) {
            $container->get(RbacManagerInterface::class)->assign($email, $item);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier($email);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function vet(): RecordPolicy
    {
        return new RecordPolicy('ROLE_VET', 'pet', RecordAction::Read, RuleJson::decodeString(self::DOGS), ['name', 'species']);
    }

    private function groomer(): RecordPolicy
    {
        return new RecordPolicy('ROLE_GROOMER', 'pet', RecordAction::Read, RuleJson::decodeString(self::LIGHT), ['name', 'weight']);
    }

    private function scopes(): RecordScopeInterface
    {
        return self::getContainer()->get(RecordScopeInterface::class);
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
