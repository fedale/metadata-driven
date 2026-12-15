<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;

/**
 * A package's roles in the workspace's RBAC: created, brought to a new version, and read back as
 * Role documents.
 *
 * A role of a package is an RBAC role like any other: an admin may give it more (an admin.*
 * permission, rights on a local object, a local child role), and an upgrade keeps all of that.
 * Only what a package can say (rights on the records of its objects and of those of the packages
 * it requires, on their restricted fields, the run permission of their workflows, their roles as
 * children) is the package's,
 * compared and changed: an upgrade takes away what the installed version gave and the new one no
 * longer does, nothing else.
 *
 * The RBAC keeps one text per item: a package's role keeps its label there, followed by its
 * description after " — " (as /admin/roles shows them).
 */
final class PackageRoles
{
    private const string SEPARATOR = ' — ';

    public function __construct(
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessSetupInterface $access,
    ) {
    }

    /**
     * @return array<string, string|null> the workspace's roles: name => description
     */
    public function all(): array
    {
        return $this->roles->roles();
    }

    /**
     * Creates the role, or brings it from what the instance holds of it ($mine) to the new
     * version ($theirs): its name, label, description and permissions. Its child roles come
     * after every role exists (saveIncludes()).
     *
     * @param string|null          $current the role's name now; null to create it
     * @param array<string, mixed> $mine    the role's value as the instance holds it (ItemStates); [] for a new one
     * @param array<string, mixed> $theirs  the role's value in the new version
     *
     * @throws \InvalidArgumentException a name taken, or a permission that does not exist
     */
    public function save(?string $current, array $mine, array $theirs, RoleTargets $targets): void
    {
        $name = self::string($theirs['name'] ?? null);
        $description = self::rbacDescription(self::string($theirs['label'] ?? null), \is_string($theirs['description'] ?? null) ? $theirs['description'] : null);
        foreach (self::list($theirs['workflows'] ?? null) as $workflow) {
            // A package's workflows are drafts until an admin activates them, and the activation
            // makes their run permission: a role naming one needs it now.
            [$id, $workflowName] = ($targets->workflow)($workflow);
            $this->access->ensurePermission(Permissions::workflowRun($id), $workflowName);
        }
        // A permission the instance no longer has (an object an admin deleted) is not given.
        $wanted = array_values(array_intersect(self::permissions($theirs, $targets), array_keys($this->roles->permissions())));
        if (null === $current) {
            $this->roles->createRole($name, $description, $wanted);

            return;
        }
        if ($current !== $name) {
            $this->roles->renameRole($current, $name);
        }
        if (($this->roles->roles()[$name] ?? null) !== $description) {
            $this->roles->describeRole($name, $description);
        }
        $held = $this->roles->permissionsOf($name);
        $permissions = array_values(array_unique([...array_diff($held, self::permissions($mine, $targets)), ...$wanted]));
        if ([] !== array_diff($permissions, $held) || [] !== array_diff($held, $permissions)) {
            $this->roles->setPermissions($name, $permissions);
        }
    }

    /**
     * The role's child roles as the new version says, those an admin added kept.
     *
     * @param array<string, mixed> $mine
     * @param array<string, mixed> $theirs
     *
     * @throws \InvalidArgumentException a circle with a role the instance added
     */
    public function saveIncludes(array $mine, array $theirs, RoleTargets $targets): void
    {
        $name = self::string($theirs['name'] ?? null);
        $held = $this->roles->childRolesOf($name);
        // A package's role an admin deleted stays deleted.
        $wanted = array_intersect(self::children($theirs, $targets), array_keys($this->roles->roles()));
        $children = array_values(array_unique([...array_diff($held, self::children($mine, $targets)), ...$wanted]));
        if ([] !== array_diff($children, $held) || [] !== array_diff($held, $children)) {
            $this->roles->setChildRoles($name, $children);
        }
    }

    /**
     * The roles, as Role documents: what a package can say of each, under the ids given. An
     * item named here by no id (an admin.* permission, a local object or role) is left out.
     *
     * @param array<string, string>                $roles     role name => its id; those the workspace no longer has are skipped
     * @param array<string, string>                $objects   object name => its id
     * @param array<string, array<string, string>> $fields    object name => field name => its id
     * @param array<string, string>                $workflows workflow id in the app => its id
     * @param array<string, string>                $children  role name => its id, the roles above and those of the packages required
     *
     * @return list<Document>
     */
    public function documents(array $roles, array $objects, array $fields, array $workflows, array $children): array
    {
        $all = $this->roles->roles();
        $documents = [];
        foreach ($roles as $name => $id) {
            if (!\array_key_exists($name, $all)) {
                continue;
            }
            $documents[] = $this->document($name, $id, $all[$name], $objects, $fields, $workflows, $children);
        }

        return $documents;
    }

    /**
     * What the role gives that no id names: the export refuses it, rather than leaving out a right.
     *
     * @param array<string, string>                $objects   object name => its id
     * @param array<string, array<string, string>> $fields    object name => field name => its id
     * @param array<string, string>                $workflows workflow id in the app => its id
     * @param array<string, string>                $children  role name => its id
     *
     * @return list<string> permissions and child roles, by name
     */
    public function unnamed(string $role, array $objects, array $fields, array $workflows, array $children): array
    {
        $unnamed = [];
        foreach ($this->roles->permissionsOf($role) as $permission) {
            $record = self::record($permission);
            $field = Permissions::fieldOf($permission);
            $workflow = Permissions::workflowOf($permission);
            if ((null === $record || !isset($objects[$record[0]])) && (null === $field || !isset($fields[$field[0]][$field[1]])) && (null === $workflow || !isset($workflows[$workflow]))) {
                $unnamed[] = $permission;
            }
        }
        foreach ($this->roles->childRolesOf($role) as $child) {
            if (!isset($children[$child])) {
                $unnamed[] = $child;
            }
        }

        return $unnamed;
    }

    /**
     * @return list<string> the role's permissions, by name
     */
    public function permissionsOf(string $role): array
    {
        return $this->roles->permissionsOf($role);
    }

    /**
     * @return list<string> the role's child roles, by name
     */
    public function childRolesOf(string $role): array
    {
        return $this->roles->childRolesOf($role);
    }

    /**
     * A Role document's spec as its item's value (ItemStates): the records keyed by object, the
     * fields by field.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public static function value(array $spec): array
    {
        $records = [];
        foreach (self::map($spec['records'] ?? null) as $grant) {
            $grant = self::map($grant);
            $records[self::string($grant['object'] ?? null)] = self::list($grant['actions'] ?? null);
        }
        $fields = [];
        foreach (self::map($spec['fields'] ?? null) as $grant) {
            $grant = self::map($grant);
            $fields[self::string($grant['field'] ?? null)] = self::list($grant['actions'] ?? null);
        }

        return ['records' => $records, 'fields' => $fields] + $spec;
    }

    /**
     * The path a role's document is written to: roles/sales.yaml for ROLE_SALES.
     */
    public static function path(string $name): string
    {
        return \sprintf('roles/%s.yaml', strtolower(substr($name, \strlen('ROLE_'))));
    }

    /**
     * @param array<string, string>                $objects
     * @param array<string, array<string, string>> $fields
     * @param array<string, string>                $workflows
     * @param array<string, string>                $children
     */
    private function document(string $name, string $id, ?string $text, array $objects, array $fields, array $workflows, array $children): Document
    {
        [$label, $description] = self::labelAndDescription($text, $name);
        $records = [];
        $restricted = [];
        $runs = [];
        foreach ($this->roles->permissionsOf($name) as $permission) {
            $record = self::record($permission);
            if (null !== $record && isset($objects[$record[0]])) {
                $records[$objects[$record[0]]][] = $record[1];
            }
            $field = Permissions::fieldOf($permission);
            if (null !== $field && isset($fields[$field[0]][$field[1]])) {
                $restricted[$fields[$field[0]][$field[1]]][] = $field[2]->value;
            }
            $workflow = Permissions::workflowOf($permission);
            if (null !== $workflow && isset($workflows[$workflow])) {
                $runs[] = $workflows[$workflow];
            }
        }
        $includes = array_values(array_filter(array_map(static fn (string $child): ?string => $children[$child] ?? null, $this->roles->childRolesOf($name))));

        $spec = ['name' => $name, 'label' => $label];
        if (null !== $description) {
            $spec['description'] = $description;
        }
        if ([] !== $records) {
            ksort($records);
            // The format names read, create, update and delete: sharing (RecordAction::Share)
            // is not part of it yet, and a role's share permissions stay out of its package.
            $actions = array_map(static fn (RecordAction $action): string => $action->value, RecordAction::data());
            $spec['records'] = array_map(
                // In the order the app lists actions in: read, create, update, delete.
                static fn (string $object, array $granted): array => ['object' => $object, 'actions' => array_values(array_intersect($actions, $granted))],
                array_keys($records),
                $records,
            );
        }
        if ([] !== $restricted) {
            ksort($restricted);
            $spec['fields'] = array_map(
                // read, then write.
                static fn (string $field, array $granted): array => ['field' => $field, 'actions' => array_values(array_intersect([FieldAction::Read->value, FieldAction::Write->value], $granted))],
                array_keys($restricted),
                $restricted,
            );
        }
        if ([] !== $runs) {
            sort($runs);
            $spec['workflows'] = $runs;
        }
        if ([] !== $includes) {
            sort($includes);
            $spec['includes'] = $includes;
        }

        return new Document(DocumentKind::Role, $id, $spec, self::path($name));
    }

    /**
     * The permissions a role's value gives, by name.
     *
     * @param array<string, mixed> $value
     *
     * @return list<string>
     */
    private static function permissions(array $value, RoleTargets $targets): array
    {
        $permissions = [];
        foreach (self::map($value['records'] ?? null) as $object => $actions) {
            $name = ($targets->object)((string) $object);
            foreach (self::list($actions) as $action) {
                $permissions[] = Permissions::record($name, RecordAction::from($action));
            }
        }
        foreach (self::map($value['fields'] ?? null) as $field => $actions) {
            [$object, $name] = ($targets->field)((string) $field);
            foreach (self::list($actions) as $action) {
                $permissions[] = Permissions::field($object, $name, FieldAction::from($action));
            }
        }
        foreach (self::list($value['workflows'] ?? null) as $workflow) {
            $permissions[] = Permissions::workflowRun(($targets->workflow)($workflow)[0]);
        }

        return $permissions;
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return list<string>
     */
    private static function children(array $value, RoleTargets $targets): array
    {
        return array_map(static fn (string $role): string => ($targets->role)($role), self::list($value['includes'] ?? null));
    }

    private static function rbacDescription(string $label, ?string $description): string
    {
        return null === $description || '' === $description ? $label : $label.self::SEPARATOR.$description;
    }

    /**
     * A role's label and description from its RBAC text; a role without one is labelled by its name.
     *
     * @return array{string, string|null}
     */
    private static function labelAndDescription(?string $text, string $name): array
    {
        if (null === $text || '' === $text) {
            return [$name, null];
        }
        $parts = explode(self::SEPARATOR, $text, 2);

        return [$parts[0], $parts[1] ?? null];
    }

    /**
     * The object and the action of a record permission (record.<object>.<action>), null for another.
     *
     * @return array{string, string}|null
     */
    private static function record(string $permission): ?array
    {
        return 1 === preg_match('/^record\.(.+)\.(read|create|update|delete)$/', $permission, $match) ? [$match[1], $match[2]] : null;
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        return array_values(array_filter(\is_array($value) ? $value : [], is_string(...)));
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('A value the schema requires is missing.');
    }
}
