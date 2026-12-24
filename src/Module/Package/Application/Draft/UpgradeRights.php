<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Draft;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleEditabilityInterface;
use App\Module\Package\Application\RequiredItems;
use App\Module\Package\Application\Upgrade\Change;
use App\Module\Package\Application\Upgrade\ChangeAction;
use App\Module\Package\Application\Upgrade\CurrentNames;
use App\Module\Package\Application\Upgrade\RecordsWritten;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\Package;

/**
 * What an upgrade from a draft asks besides administering the model. Its author is whoever runs
 * it, not a package's: it does to the workspace's records, roles and workflows only what they
 * could do there by hand.
 *
 * - records it writes, creates or deletes, those deleted by cascade too: that right on the
 *   object, with no condition;
 * - a role the workspace has, maybe given to members: managing the roles, a role they may edit,
 *   and no right it gains that they don't hold. A right on what this version adds is given
 *   freely, as an install gives it: there is nothing there yet;
 * - a workflow the workspace has, stopped or given a new draft: managing the workflows. One this
 *   version adds is a draft of its own, as an install leaves it.
 */
final readonly class UpgradeRights
{
    public function __construct(
        private AccessCheckerInterface $access,
        private RecordPoliciesInterface $policies,
        private RoleEditabilityInterface $roles,
        private PackageItemRepository $items,
        private FieldTypeCatalog $fieldTypes,
    ) {
    }

    /**
     * @param list<Change>         $changes  those to apply
     * @param list<RecordsWritten> $writes
     * @param Package              $theirs   the new version
     * @param Package              $mine     what the instance holds
     * @param RequiredItems        $required the items of the packages it requires
     *
     * @return list<string> why not; none when they may
     */
    public function refusals(array $changes, array $writes, Package $theirs, Package $mine, RequiredItems $required): array
    {
        $refusals = [];
        foreach ($writes as $write) {
            if (!$this->policies->holdsUnconditionally($write->object, $write->action)) {
                $refusals[] = \sprintf('It would %s records of "%s" (%s), which you may not do, or not to all of them.', $write->action->value, $write->object, $write->where);
            }
        }
        foreach ($changes as $change) {
            if ('workflow' === $change->state()->kind && null !== $change->mine && !$this->access->canManageWorkflows()) {
                $refusals[] = \sprintf('It would %s the workflow "%s", which needs the permission to manage them (admin.workflows).', ChangeAction::Remove === $change->action ? 'stop' : 'change', $change->state()->id);
            }
            if ('role' === $change->state()->kind && ChangeAction::Remove !== $change->action && null !== $change->mine) {
                $refusals = [...$refusals, ...$this->role($change, $theirs, $mine, $required)];
            }
        }

        return array_values(array_unique($refusals));
    }

    /**
     * @return list<string>
     */
    private function role(Change $change, Package $theirs, Package $mine, RequiredItems $required): array
    {
        $old = self::map($change->mine?->value);
        $name = \is_string($old['name'] ?? null) ? $old['name'] : '';
        if (!$this->access->canManageRoles()) {
            return [\sprintf('It would change the role "%s", which needs the permission to manage them (admin.roles).', $name)];
        }
        if (!$this->roles->isEditable($name)) {
            return [\sprintf('You may not change the role "%s": it gives, or is held by someone holding, more than you do.', $name)];
        }
        $refusals = [];
        foreach ($this->gained($old, self::map($change->theirs?->value), $theirs, $mine, $required) as $right) {
            $refusals[] = \sprintf('It would give "%s" to the role "%s": you do not hold it, or hold it only on some records.', $right, $name);
        }

        return $refusals;
    }

    /**
     * What the role gains that they may not give.
     *
     * @param array<mixed>        $old  the role's value here (ItemStates); [] for a role this version adds
     * @param array<mixed>        $new
     * @param array<string, true> $seen the added roles already looked into
     *
     * @return list<string>
     */
    private function gained(array $old, array $new, Package $theirs, Package $mine, RequiredItems $required, array $seen = []): array
    {
        $names = new CurrentNames($this->fieldTypes);
        $names->learn($mine);
        $names->learnRequired($required);
        $refused = [];
        foreach (self::map($new['records'] ?? null) as $object => $actions) {
            foreach (array_diff(self::list($actions), self::list(self::map($old['records'] ?? null)[$object] ?? null)) as $action) {
                if ($names->hasObject((string) $object) && !$this->policies->holdsUnconditionally($names->object((string) $object), RecordAction::from($action))) {
                    $refused[] = Permissions::record($names->object((string) $object), RecordAction::from($action));
                }
            }
        }
        foreach (self::map($new['fields'] ?? null) as $field => $actions) {
            foreach (array_diff(self::list($actions), self::list(self::map($old['fields'] ?? null)[$field] ?? null)) as $action) {
                if (!$names->hasField((string) $field)) {
                    continue;
                }
                $permission = Permissions::field($names->objectOfField((string) $field), $names->field((string) $field), FieldAction::from($action));
                if (!$this->access->holds($permission)) {
                    $refused[] = $permission;
                }
            }
        }
        foreach (array_diff(self::list($new['workflows'] ?? null), self::list($old['workflows'] ?? null)) as $workflow) {
            $id = $required->workflowUuid($workflow) ?? $this->workflow($workflow, $mine);
            if (null !== $id && !$this->access->holds(Permissions::workflowRun($id))) {
                $refused[] = Permissions::workflowRun($id);
            }
        }
        foreach (array_diff(self::list($new['includes'] ?? null), self::list($old['includes'] ?? null)) as $included) {
            $role = $required->role($included) ?? self::spec($mine, $included)['name'] ?? null;
            if (\is_string($role)) {
                if (!$this->access->canGrant($role)) {
                    $refused[] = $role;
                }
            } elseif (!isset($seen[$included])) {
                // A role this version adds: what it gives.
                $seen[$included] = true;
                $refused = [...$refused, ...$this->gained([], self::rights(self::spec($theirs, $included)), $theirs, $mine, $required, $seen)];
            }
        }

        return $refused;
    }

    /**
     * The id here of a workflow of the package; null for one this version adds.
     */
    private function workflow(string $id, Package $mine): ?string
    {
        foreach ($this->items->itemsOf($mine->name()) as $item) {
            if (ItemKind::Workflow === $item->getKind() && $id === $item->getItemId()) {
                return $item->getLocalId();
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed> the spec of a role of the package, [] when it has none of that id
     */
    private static function spec(Package $package, string $id): array
    {
        foreach ($package->documentsOf(DocumentKind::Role) as $role) {
            if ($id === $role->id) {
                return $role->spec;
            }
        }

        return [];
    }

    /**
     * A role's spec with its rights by object and by field, as ItemStates has them.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function rights(array $spec): array
    {
        $rights = $spec;
        foreach (['records' => 'object', 'fields' => 'field'] as $list => $of) {
            $rights[$list] = [];
            foreach (self::map($spec[$list] ?? null) as $grant) {
                if (\is_array($grant) && \is_string($grant[$of] ?? null)) {
                    $rights[$list][$grant[$of]] = $grant['actions'] ?? [];
                }
            }
        }

        return $rights;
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
        return array_values(array_filter(self::map($value), is_string(...)));
    }
}
