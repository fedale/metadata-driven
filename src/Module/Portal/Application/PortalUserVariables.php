<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Portal\Contract\PortalPrincipalInterface;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The rules' $MY_RECORD.<object>, one per portal object of the workspace: the id of the record
 * the portal user is, when they signed in to that object's portal or an application they allowed
 * acts for them (PortalPrincipalInterface). A portal role's
 * condition such as customer = $MY_RECORD.customer gives a customer the orders that are theirs.
 *
 * One variable per portal object, never a single $MY_RECORD: record ids are only unique within an
 * object (integer keys repeat across objects), so an employee whose id is a customer's would
 * otherwise read that customer's orders. Whoever else acts (a member, an API key, a portal user
 * of another object) has no value: the rule fails for them.
 *
 * The list depends on the workspace: kept per workspace for the request, as rules ask for it
 * often (RuleVariables gathers on each call).
 */
#[AutoconfigureTag(VariableProviderInterface::TAG)]
final class PortalUserVariables implements VariableProviderInterface, ResetInterface
{
    public const string PREFIX = 'MY_RECORD.';

    /** @var array<string, list<VariableDefinition>> by workspace id */
    private array $variables = [];

    public function __construct(
        private readonly PortalObjects $objects,
        private readonly CurrentWorkspace $workspace,
        private readonly Security $security,
    ) {
    }

    public function variables(): array
    {
        // No workspace (the system console): no portal_object table to read.
        if (!$this->workspace->isSelected()) {
            return [];
        }

        return $this->variables[$this->workspace->id()] ??= array_map(
            static fn (string $object): VariableDefinition => new VariableDefinition(self::PREFIX.$object, 'portal.variable.my_record', ValueType::Id),
            array_keys($this->objects->all()),
        );
    }

    public function value(string $name): mixed
    {
        $user = $this->security->getUser();
        if (!$user instanceof PortalPrincipalInterface || self::PREFIX.$user->portalObject() !== $name) {
            return null;
        }

        return $user->portalRecordId();
    }

    public function reset(): void
    {
        $this->variables = [];
    }
}
