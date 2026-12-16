<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Access;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Rule\Contract\RuleJson;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\CreatesPetObject;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A permission held with conditions is not one to give: a vet edits dogs only, and gives no one
 * (a member, an API key) the role of the clerk, who edits every pet.
 */
final class GrantWithConditionsTest extends KernelTestCase
{
    use CreatesPetObject;

    private const string VET = 'bruno@example.com';

    private AccessCheckerInterface $access;

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createPetObject($container);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $edit = Permissions::record('pet', RecordAction::Update);
        $roles->createRole('ROLE_VET', null, [$edit]);
        $roles->createRole('ROLE_CLERK', null, [$edit]);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Update, RuleJson::decodeString('{"field":"species","op":"eq","value":"dog"}')));
        $this->access = $container->get(AccessCheckerInterface::class);

        $container->get(UserManagerInterface::class)->createUser(self::VET, 'correct horse battery staple');
        $this->assign('ROLE_VET');
        $user = $container->get(UserProvider::class)->loadUserByIdentifier(self::VET);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    public function testAWiderRoleIsNotTheirsToGive(): void
    {
        $edit = Permissions::record('pet', RecordAction::Update);
        self::assertTrue($this->access->holds($edit));
        self::assertTrue($this->access->userHolds(self::VET, $edit));

        foreach ([$edit, 'ROLE_CLERK'] as $item) {
            self::assertFalse($this->access->canGrant($item), $item);
            self::assertFalse($this->access->userCanGrant(self::VET, $item), $item);
        }
    }

    public function testTheirOwnRoleIsWithItsConditions(): void
    {
        self::assertTrue($this->access->canGrant('ROLE_VET'));
        self::assertTrue($this->access->userCanGrant(self::VET, 'ROLE_VET'));
    }

    public function testOneRoleGivingItWithNoConditionIsEnough(): void
    {
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_EDITOR', null, [Permissions::record('pet', RecordAction::Update)]);
        $this->assign('ROLE_EDITOR');

        self::assertTrue($this->access->userCanGrant(self::VET, 'ROLE_CLERK'));
    }

    public function testNoApiKeyActsAsTheWiderRole(): void
    {
        $keys = self::getContainer()->get(ApiKeyManager::class);
        self::assertSame(['ROLE_VET'], array_values(array_intersect(array_keys($keys->rolesGivableBy(self::VET)), ['ROLE_VET', 'ROLE_CLERK'])));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('You cannot give the role ROLE_CLERK');
        $keys->create('Clerk', 'ROLE_CLERK', null, self::VET);
    }

    private function assign(string $role): void
    {
        self::getContainer()->get(RbacManagerInterface::class)->assign(self::VET, $role);
    }
}
