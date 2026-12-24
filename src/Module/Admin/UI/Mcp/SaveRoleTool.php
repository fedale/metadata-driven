<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleEditabilityInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * save_role: a role made, or its record permissions changed, as the roles page allows them: only
 * a role you may change (RoleEditability), and giving only what you hold with no condition. Its
 * other permissions, the roles it includes and its conditions stay with the roles page.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class SaveRoleTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private McpRoles $describer,
        private WorkspaceRolesInterface $roles,
        private RoleEditabilityInterface $editability,
        private AccessCheckerInterface $access,
        private RecordPoliciesInterface $policies,
    ) {
    }

    public function name(): string
    {
        return 'save_role';
    }

    public function title(): string
    {
        return 'Save a role';
    }

    public function description(): string
    {
        return 'Makes a role, or changes one: its description, and for each object named the record actions it gives, exactly those listed (an empty list for none); the objects not named keep theirs, and so do its other permissions and the roles it includes. You give only what you hold yourself with no condition, and change only a role list_roles calls editable. Assigning roles to people is done on the admin pages.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'role' => ['type' => 'string', 'description' => 'ROLE_ and capitals: ROLE_SALES (ROLE_ is added when missing).', 'maxLength' => 64],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'records' => [
                    'type' => 'object',
                    'description' => 'Object name => the record actions the role gives on it.',
                    'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_map(static fn (RecordAction $action): string => $action->value, RecordAction::cases())], 'uniqueItems' => true],
                ],
            ],
            'required' => ['role'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // What it takes from a role is taken from whoever holds it.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->roleManager(true);
        $role = strtoupper(McpModel::text($arguments['role']));
        $role = str_starts_with($role, 'ROLE_') ? $role : 'ROLE_'.$role;
        $exists = \array_key_exists($role, $this->roles->roles());
        if ($exists && !$this->editability->isEditable($role)) {
            throw new McpToolFailed(\sprintf('You may not change "%s": it gives, or is held by someone holding, more than you do. Another administrator changes it.', $role));
        }
        $current = $exists ? $this->roles->permissionsOf($role) : [];
        $permissions = $this->permissions($current, \is_array($arguments['records'] ?? null) ? $arguments['records'] : []);
        $description = isset($arguments['description']) ? McpModel::text($arguments['description']) : null;
        try {
            if (!$exists) {
                $this->roles->createRole($role, '' === $description ? null : $description, $permissions);
            } else {
                $this->roles->setPermissions($role, $permissions);
                if (null !== $description) {
                    $this->roles->describeRole($role, '' === $description ? null : $description);
                }
            }
        } catch (\InvalidArgumentException $e) {
            throw new McpToolFailed($e->getMessage(), 0, $e);
        }

        return $this->describer->describe($role);
    }

    /**
     * The role's permissions once the objects named have the actions given, each permission it
     * gains checked as one you may give.
     *
     * @param list<string> $current
     * @param array<mixed> $records
     *
     * @return list<string>
     *
     * @throws McpToolFailed
     */
    private function permissions(array $current, array $records): array
    {
        $named = [];
        $given = [];
        foreach ($records as $object => $actions) {
            $object = (string) $object;
            $named[$object] = true;
            foreach (\is_array($actions) ? $actions : [] as $action) {
                $action = RecordAction::tryFrom(McpModel::text($action)) ?? throw new McpToolFailed(\sprintf('No record action "%s".', McpModel::text($action)));
                $permission = Permissions::record($object, $action);
                if (!\in_array($permission, $current, true) && !($this->access->holds($permission) && $this->policies->holdsUnconditionally($object, $action))) {
                    throw new McpToolFailed(\sprintf('You may not give "%s": you do not hold it, or hold it only on some records.', $permission));
                }
                $given[] = $permission;
            }
        }
        // The record permissions of the objects not named, and every other permission, stay.
        $kept = array_filter($current, static fn (string $permission): bool => !isset($named[Permissions::recordOf($permission)[0] ?? '']));

        return array_values(array_unique([...$kept, ...$given]));
    }
}
