<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Portal;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Application\Security\PortalUser;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Record\Application\Activity\RecordActors;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\CreatesPortalCustomers;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Portal roles (RoleAudience::Portal): given to portal users only, records and fields only, a
 * portal object's default role given with the access; $MY_RECORD.<object> narrowing what a portal
 * user reads to what is theirs; and a portal user named by their record in the history.
 */
final class PortalRolesTest extends KernelTestCase
{
    use CreatesPortalCustomers;

    private WorkspaceRolesInterface $roles;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::createCustomers($container);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $this->roles = $container->get(WorkspaceRolesInterface::class);
    }

    public function testAPortalRoleIsListedApartAndKeepsItsAudienceThroughARename(): void
    {
        $this->roles->createRole('ROLE_CLERK', null, []);
        $this->roles->createRole('ROLE_CUSTOMER', 'Customer', [], RoleAudience::Portal);

        self::assertContains('ROLE_CLERK', array_keys($this->roles->roles()));
        self::assertNotContains('ROLE_CUSTOMER', array_keys($this->roles->roles()));
        self::assertSame(['ROLE_CUSTOMER' => 'Customer'], $this->roles->roles(RoleAudience::Portal));
        self::assertContains('ROLE_CUSTOMER', array_keys($this->roles->roles(null)));
        self::assertContains('ROLE_CLERK', array_keys($this->roles->roles(null)));

        $this->roles->renameRole('ROLE_CUSTOMER', 'ROLE_CLIENT');
        self::assertSame(RoleAudience::Portal, $this->roles->audienceOf('ROLE_CLIENT'));
        self::assertNotContains('ROLE_CLIENT', array_keys($this->roles->roles()));
    }

    public function testAPortalRoleGivesRecordsAndFieldsOnly(): void
    {
        $this->roles->createRole('ROLE_CUSTOMER', null, [Permissions::record('customer', RecordAction::Read)], RoleAudience::Portal);

        foreach ([Permissions::PORTAL, Permissions::API_TOKENS, Permissions::ASSISTANT, Permissions::PERSONAL_DASHBOARDS, Permissions::MESSAGES] as $permission) {
            try {
                $this->roles->setPermissions('ROLE_CUSTOMER', [$permission]);
                self::fail(\sprintf('%s is refused.', $permission));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('A portal role gives records and fields only', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->roles->createRole('ROLE_PORTAL_ADMIN', null, [Permissions::ROLES], RoleAudience::Portal);
    }

    public function testRolesIncludeAndAreGivenWithinTheirAudienceOnly(): void
    {
        $this->roles->createRole('ROLE_CLERK', null, []);
        $this->roles->createRole('ROLE_CUSTOMER', null, [], RoleAudience::Portal);
        $this->roles->createRole('ROLE_GOLD', null, [], RoleAudience::Portal);

        $this->roles->setChildRoles('ROLE_GOLD', ['ROLE_CUSTOMER']);
        self::assertSame(['ROLE_CUSTOMER'], $this->roles->childRolesOf('ROLE_GOLD'));
        foreach ([['ROLE_CLERK', 'ROLE_CUSTOMER'], ['ROLE_GOLD', 'ROLE_CLERK']] as [$role, $child]) {
            try {
                $this->roles->setChildRoles($role, [$child]);
                self::fail(\sprintf('%s may not include %s.', $role, $child));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('A role includes roles given to the same people only', $e->getMessage());
            }
        }

        foreach ([['ada@example.com', 'ROLE_CUSTOMER'], [PortalIdentity::RBAC_PREFIX.'0193d0c4-0000-7000-8000-000000000000', 'ROLE_CLERK']] as [$user, $role]) {
            try {
                $this->roles->setRoles($user, [$role]);
                self::fail(\sprintf('%s may not hold %s.', $user, $role));
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->roles->rolesOf($user));
            }
        }
    }

    public function testThePortalObjectsDefaultRoleIsGivenWithTheAccessAndFollowsTheRole(): void
    {
        $container = self::getContainer();
        $this->roles->createRole('ROLE_CLERK', null, []);
        $this->roles->createRole('ROLE_CUSTOMER', null, [], RoleAudience::Portal);
        $objects = $container->get(PortalObjects::class);
        try {
            $objects->setDefaultRole('customer', 'ROLE_CLERK');
            self::fail('A member\'s role is no default role.');
        } catch (PortalRefused $refused) {
            self::assertSame('portal.object.not_a_portal_role', $refused->text->key);
        }
        $objects->setDefaultRole('customer', 'ROLE_CUSTOMER');
        $objects->enable('customer', 'email');
        self::assertSame('ROLE_CUSTOMER', self::defaultRole(), 'The settings saved again keep it.');

        $access = $container->get(PortalAccess::class);
        $identity = $access->give('customer', self::createCustomer($container, 'Mario Rossi', 'mario@example.com'), 'a portal passphrase');
        self::assertSame(['ROLE_CUSTOMER'], $access->rolesOf($identity));

        $this->roles->renameRole('ROLE_CUSTOMER', 'ROLE_CLIENT');
        self::assertSame('ROLE_CLIENT', self::defaultRole());
        self::assertSame(['ROLE_CLIENT'], $access->rolesOf($identity));

        $access->remove($identity);
        self::assertSame([], $this->roles->rolesOf($identity->rbacId()), 'The access removed takes its roles.');

        $this->roles->deleteRole('ROLE_CLIENT');
        self::assertNull(self::defaultRole());
    }

    public function testAPortalUserReadsTheRecordsThatAreTheirsThroughMyRecord(): void
    {
        $container = self::getContainer();
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('order', 'Order', 'Orders'));
        $field = $container->get(CreateFieldHandler::class);
        $field(new CreateFieldCommand('order', 'code', 'text', 'Code'));
        $field(new CreateFieldCommand('order', 'customer', 'relation', 'Customer', settings: ['target' => 'customer']));
        $container->get(PermissionSynchronizer::class)->syncAll();
        $records = $container->get(RecordManagerInterface::class);
        $mario = self::createCustomer($container, 'Mario Rossi', 'mario@example.com');
        $lucia = self::createCustomer($container, 'Lucia Bianchi', 'lucia@example.com');
        $records->create(new RecordInput('order', ['code' => 'A-1', 'customer' => $mario]));
        $records->create(new RecordInput('order', ['code' => 'A-2', 'customer' => $mario]));
        $records->create(new RecordInput('order', ['code' => 'B-1', 'customer' => $lucia]));

        $this->roles->createRole('ROLE_CUSTOMER', null, [], RoleAudience::Portal);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_CUSTOMER', 'order', RecordAction::Read, RuleJson::decodeString('{"field":"customer","op":"eq","value":{"var":"MY_RECORD.customer"}}')));
        $container->get(PortalObjects::class)->setDefaultRole('customer', 'ROLE_CUSTOMER');
        $identity = $container->get(PortalAccess::class)->give('customer', $mario, 'a portal passphrase');

        self::assertContains('MY_RECORD.customer', array_map(static fn ($definition): string => $definition->name, $container->get(RuleVariablesInterface::class)->definitions()));

        $this->signInAsPortalUser($identity);
        self::assertSame($mario, $container->get(RuleVariablesInterface::class)->values()->get('MY_RECORD.customer'));
        $found = $container->get(RecordFinderInterface::class)->search('order', []);
        self::assertSame(['A-1', 'A-2'], array_map(static fn (RecordOutput $order): mixed => $order->get('code'), $found->records));
    }

    public function testRenamingThePortalObjectRenamesItsVariableInTheRoles(): void
    {
        $container = self::getContainer();
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('order', 'Order', 'Orders'));
        $field = $container->get(CreateFieldHandler::class);
        $field(new CreateFieldCommand('order', 'code', 'text', 'Code'));
        $field(new CreateFieldCommand('order', 'customer', 'relation', 'Customer', settings: ['target' => 'customer']));
        $container->get(PermissionSynchronizer::class)->syncAll();
        $records = $container->get(RecordManagerInterface::class);
        $mario = self::createCustomer($container, 'Mario Rossi', 'mario@example.com');
        $records->create(new RecordInput('order', ['code' => 'A-1', 'customer' => $mario]));
        $records->create(new RecordInput('order', ['code' => 'B-1', 'customer' => self::createCustomer($container, 'Lucia Bianchi', 'lucia@example.com')]));
        $this->roles->createRole('ROLE_CUSTOMER', null, [], RoleAudience::Portal);
        $policies = $container->get(RecordPoliciesInterface::class);
        $mine = RuleJson::decodeString('{"field":"customer","op":"eq","value":{"var":"MY_RECORD.customer"}}');
        $policies->save(new RecordPolicy('ROLE_CUSTOMER', 'order', RecordAction::Read, $mine));
        $policies->save(new RecordPolicy('ROLE_CUSTOMER', 'order', RecordAction::Update, $mine, validation: $mine, presets: ['customer' => Reference::variable('MY_RECORD.customer')]));
        $container->get(PortalObjects::class)->setDefaultRole('customer', 'ROLE_CUSTOMER');
        $identity = $container->get(PortalAccess::class)->give('customer', $mario, 'a portal passphrase');

        $container->get(MetadataManagerInterface::class)->renameObject('customer', 'client');

        $renamed = '{"field":"customer","op":"eq","value":{"var":"MY_RECORD.client"}}';
        $read = $policies->find('ROLE_CUSTOMER', 'order', RecordAction::Read);
        $update = $policies->find('ROLE_CUSTOMER', 'order', RecordAction::Update);
        self::assertNotNull($read?->itemRule);
        self::assertNotNull($update?->itemRule);
        self::assertNotNull($update->validation);
        self::assertSame($renamed, RuleJson::encodeString($read->itemRule));
        self::assertSame([$renamed, $renamed], [RuleJson::encodeString($update->itemRule), RuleJson::encodeString($update->validation)]);
        self::assertEquals(['customer' => Reference::variable('MY_RECORD.client')], $update->presets);
        self::assertContains('MY_RECORD.client', array_map(static fn ($definition): string => $definition->name, $container->get(RuleVariablesInterface::class)->definitions()));

        // Their orders still: the condition names the variable the portal now defines.
        $identity = $container->get(PortalIdentityRepository::class)->find($identity->id);
        self::assertNotNull($identity);
        $this->signInAsPortalUser($identity);
        $found = $container->get(RecordFinderInterface::class)->search('order', []);
        self::assertSame(['A-1'], array_map(static fn (RecordOutput $order): mixed => $order->get('code'), $found->records));
    }

    public function testAMemberAndAnotherPortalsUserHaveNoRecordOfTheirs(): void
    {
        $container = self::getContainer();
        self::createEmployees($container);
        $identity = $container->get(PortalAccess::class)->give('employee', self::createEmployee($container, 'nina@example.com'), 'a portal passphrase');

        $this->signInAsPortalUser($identity);
        self::assertNull($container->get(RuleVariablesInterface::class)->values()->get('MY_RECORD.customer'));
        self::assertSame($identity->recordId, $container->get(RuleVariablesInterface::class)->values()->get('MY_RECORD.employee'));

        $container->get(UserManagerInterface::class)->createUser('ada@example.com', 'correct horse battery staple', 'Ada', 'Lovelace');
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('ada@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        self::assertNull($container->get(RuleVariablesInterface::class)->values()->get('MY_RECORD.employee'));
    }

    public function testAPortalUserIsNamedByTheirRecordInTheHistory(): void
    {
        $container = self::getContainer();
        $identity = $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Mario Rossi', 'mario@example.com'), 'a portal passphrase');
        $actors = $container->get(RecordActors::class);

        self::assertSame('Mario Rossi · Customer portal', $actors->label($identity->rbacId()));
        self::assertSame('ada@example.com', $actors->label('ada@example.com'));
        self::assertSame('A portal user, removed', $actors->label(PortalIdentity::RBAC_PREFIX.'0193d0c4-0000-7000-8000-000000000000'));
        self::assertNull($actors->label(null));
    }

    private function signInAsPortalUser(PortalIdentity $identity): void
    {
        $container = self::getContainer();
        $user = PortalUser::of($identity, $container->get(CurrentWorkspace::class)->id());
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'portal', $user->getRoles()));
    }

    private static function defaultRole(): ?string
    {
        return self::getContainer()->get(PortalObjects::class)->find('customer')?->defaultRole;
    }
}
