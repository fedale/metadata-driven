<?php

declare(strict_types=1);

namespace App\Module\Access\Application\Policy;

use App\Module\Access\Application\ActingPrincipal;
use App\Module\Access\Application\RoleHierarchy;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Event\FieldDefinitionPurged;
use App\Module\Metadata\Contract\Event\FieldDefinitionRenamed;
use App\Module\Metadata\Contract\Event\ObjectDefinitionPurged;
use App\Module\Metadata\Contract\Event\ObjectDefinitionRenamed;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleFields;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\RuleVariableNames;
use App\Shared\Transaction\TransactionRunner;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\AccessManagerInterface;
use Fedale\RbacBundle\Contract\ItemStorageInterface;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The record policies, in the auth_record_policy table of the workspace's data schema (found through
 * the session's search_path, as fedale/rbac-bundle's tables are). No foreign key ties a row to
 * its role: renaming an RBAC item makes a new one and drops the old, which would cascade. The
 * policies follow their role from WorkspaceRoles instead, and their object and fields from the
 * metadata's events, in the transaction making the change.
 */
final class RecordPolicies implements RecordPoliciesInterface, ResetInterface
{
    private const string TABLE = 'auth_record_policy';

    /**
     * "<role> <object>.<action>" of every policy, read once a request for holdsUnconditionally(),
     * which a role's page asks for each of its cells; forgotten on every change and between
     * requests (a worker serves many).
     *
     * @var list<string>|null
     */
    private ?array $conditioned = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionRunner $transactions,
        private readonly RbacManagerInterface $rbac,
        private readonly ItemStorageInterface $items,
        private readonly AccessManagerInterface $access,
        private readonly RoleHierarchy $hierarchy,
        private readonly MetadataRegistryInterface $metadata,
        private readonly ActingPrincipal $principal,
        private readonly ClockInterface $clock,
    ) {
    }

    public function find(string $role, string $object, RecordAction $action): ?RecordPolicy
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE role = ? AND object = ? AND action = ?',
            [$role, $object, $action->value],
        );

        return false === $row ? null : self::policy($row);
    }

    public function ofRole(string $role): array
    {
        return array_map(self::policy(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE role = ? ORDER BY object, action',
            [$role],
        ));
    }

    public function ofAction(string $object, RecordAction $action): array
    {
        $policies = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' WHERE object = ? AND action = ?', [$object, $action->value]) as $row) {
            $policy = self::policy($row);
            $policies[$policy->role] = $policy;
        }

        return $policies;
    }

    public function save(RecordPolicy $policy): void
    {
        $item = $this->items->getItem($policy->role);
        if (null === $item || !$item->isRole()) {
            throw new \InvalidArgumentException(\sprintf('There is no role "%s".', $policy->role));
        }
        if (!$this->metadata->hasObject($policy->object)) {
            throw new \InvalidArgumentException(\sprintf('There is no object "%s".', $policy->object));
        }
        $this->reset();
        $policy = $policy->forAction();
        $permission = Permissions::record($policy->object, $policy->action);
        $this->transactions->run(function () use ($policy, $permission): void {
            if (!\in_array($permission, $this->items->getChildren($policy->role), true)) {
                $this->rbac->addChild($policy->role, $permission);
            }
            $this->connection->executeStatement(
                'INSERT INTO '.self::TABLE.' (role, object, action, item_rule, fields, validation, presets, updated_at)
                 VALUES (:role, :object, :action, :item_rule, :fields, :validation, :presets, :updated_at)
                 ON CONFLICT (role, object, action) DO UPDATE SET item_rule = EXCLUDED.item_rule, fields = EXCLUDED.fields,
                     validation = EXCLUDED.validation, presets = EXCLUDED.presets, updated_at = EXCLUDED.updated_at',
                [...self::columns($policy), 'role' => $policy->role, 'object' => $policy->object, 'action' => $policy->action->value, 'updated_at' => $this->now()],
            );
        });
    }

    public function remove(string $role, string $object, RecordAction $action): void
    {
        $this->reset();
        $this->connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE role = ? AND object = ? AND action = ?', [$role, $object, $action->value]);
    }

    public function holdsUnconditionally(string $object, RecordAction $action): bool
    {
        return null !== $this->principal->identifier()
            && $this->access->can(Permissions::record($object, $action))
            && $this->givenUnconditionally($this->principal->assigned(), $object, $action);
    }

    public function givenUnconditionally(array $assigned, string $object, RecordAction $action): bool
    {
        $permission = Permissions::record($object, $action);
        // Assigned the permission itself: no role, so no policy, stands in between.
        if (\in_array($permission, $assigned, true)) {
            return true;
        }
        $roles = $this->hierarchy->expand($assigned);
        if (\in_array(Permissions::SUPER_ADMIN_ROLE, $roles, true)) {
            return true;
        }
        $this->conditioned ??= array_map(
            static fn (array $row): string => \sprintf('%s %s.%s', self::text($row['role']), self::text($row['object']), self::text($row['action'])),
            $this->connection->fetchAllAssociative('SELECT role, object, action FROM '.self::TABLE),
        );
        foreach ($roles as $role) {
            if (!\in_array(\sprintf('%s %s.%s', $role, $object, $action->value), $this->conditioned, true) && \in_array($permission, $this->items->getChildren($role), true)) {
                return true;
            }
        }

        return false;
    }

    public function reset(): void
    {
        $this->conditioned = null;
    }

    /**
     * A role renamed (WorkspaceRoles::renameRole()): its policies go with it.
     */
    public function renameRole(string $role, string $name): void
    {
        $this->reset();
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET role = ? WHERE role = ?', [$name, $role]);
    }

    /**
     * A role deleted (WorkspaceRoles::deleteRole()).
     */
    public function removeRole(string $role): void
    {
        $this->reset();
        $this->connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE role = ?', [$role]);
    }

    /**
     * The role's permissions now (WorkspaceRoles::setPermissions()): a policy whose permission the
     * role lost goes, as the custom cell turned to deny.
     *
     * @param list<string> $permissions
     */
    public function keepPermitted(string $role, array $permissions): void
    {
        foreach ($this->ofRole($role) as $policy) {
            if (!\in_array(Permissions::record($policy->object, $policy->action), $permissions, true)) {
                $this->remove($role, $policy->object, $policy->action);
            }
        }
    }

    #[AsEventListener]
    public function onObjectRenamed(ObjectDefinitionRenamed $event): void
    {
        $this->reset();
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET object = ? WHERE object = ?', [$event->newName, $event->before->name]);
    }

    #[AsEventListener]
    public function onObjectPurged(ObjectDefinitionPurged $event): void
    {
        $this->reset();
        $this->connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE object = ?', [$event->object->name]);
    }

    public function renameVariable(string $from, string $to): void
    {
        $this->reset();
        $policies = array_map(self::policy(...), $this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE));
        foreach ($policies as $policy) {
            $this->rewrite($policy, new RecordPolicy(
                $policy->role,
                $policy->object,
                $policy->action,
                null === $policy->itemRule ? null : RuleVariableNames::rename($policy->itemRule, $from, $to),
                $policy->fields,
                null === $policy->validation ? null : RuleVariableNames::rename($policy->validation, $from, $to),
                array_map(static fn (mixed $value): mixed => RuleVariableNames::value($value, $from, $to), $policy->presets),
            ));
        }
    }

    /**
     * The field's new name in the field lists, the presets and the rules.
     */
    #[AsEventListener]
    public function onFieldRenamed(FieldDefinitionRenamed $event): void
    {
        foreach ($this->ofObject($event->before->name) as $policy) {
            $this->rewrite($policy, new RecordPolicy(
                $policy->role,
                $policy->object,
                $policy->action,
                null === $policy->itemRule ? null : RuleFields::rename($policy->itemRule, $event->fieldName, $event->newName),
                null === $policy->fields ? null : array_map(static fn (string $field): string => $field === $event->fieldName ? $event->newName : $field, $policy->fields),
                null === $policy->validation ? null : RuleFields::rename($policy->validation, $event->fieldName, $event->newName),
                self::renameKey($policy->presets, $event->fieldName, $event->newName),
            ));
        }
    }

    /**
     * The field leaves the field lists and the presets. A rule naming it keeps the name and no
     * longer fits the object: the role's page flags it, rather than the rule silently allowing
     * more rows than it was written for.
     */
    #[AsEventListener]
    public function onFieldPurged(FieldDefinitionPurged $event): void
    {
        $name = $event->field->name;
        foreach ($this->ofObject($event->object->name) as $policy) {
            $presets = $policy->presets;
            unset($presets[$name]);
            $this->rewrite($policy, new RecordPolicy(
                $policy->role,
                $policy->object,
                $policy->action,
                $policy->itemRule,
                null === $policy->fields ? null : array_values(array_diff($policy->fields, [$name])),
                $policy->validation,
                $presets,
            ));
        }
    }

    /**
     * @return list<RecordPolicy>
     */
    private function ofObject(string $object): array
    {
        return array_map(self::policy(...), $this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' WHERE object = ?', [$object]));
    }

    private function rewrite(RecordPolicy $before, RecordPolicy $after): void
    {
        $columns = self::columns($after);
        if ($columns === self::columns($before)) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET item_rule = :item_rule, fields = :fields, validation = :validation, presets = :presets, updated_at = :updated_at
             WHERE role = :role AND object = :object AND action = :action',
            [...$columns, 'role' => $after->role, 'object' => $after->object, 'action' => $after->action->value, 'updated_at' => $this->now()],
        );
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }

    /**
     * @return array{item_rule: ?string, fields: ?string, validation: ?string, presets: string}
     */
    private static function columns(RecordPolicy $policy): array
    {
        $presets = [];
        foreach ($policy->presets as $field => $value) {
            $presets[$field] = $value instanceof Reference ? ['var' => $value->name] : $value;
        }

        return [
            'item_rule' => null === $policy->itemRule ? null : RuleJson::encodeString($policy->itemRule),
            'fields' => null === $policy->fields ? null : json_encode($policy->fields, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'validation' => null === $policy->validation ? null : RuleJson::encodeString($policy->validation),
            'presets' => json_encode((object) $presets, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function policy(array $row): RecordPolicy
    {
        $presets = [];
        foreach (self::json($row['presets']) ?? [] as $field => $value) {
            $presets[(string) $field] = \is_array($value) && \is_string($value['var'] ?? null) ? Reference::variable($value['var']) : $value;
        }
        $fields = self::json($row['fields']);

        return new RecordPolicy(
            self::text($row['role']),
            self::text($row['object']),
            RecordAction::from(self::text($row['action'])),
            self::rule($row['item_rule']),
            null === $fields ? null : array_values(array_filter($fields, \is_string(...))),
            self::rule($row['validation']),
            $presets,
        );
    }

    private static function rule(mixed $json): ?Rule
    {
        return \is_string($json) ? RuleJson::decodeString($json) : null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function json(mixed $json): ?array
    {
        if (!\is_string($json)) {
            return null;
        }
        $data = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);

        return \is_array($data) ? $data : null;
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \UnexpectedValueException('A record policy row has no text where one is expected.');
    }

    /**
     * @param array<string, mixed> $presets
     *
     * @return array<string, mixed>
     */
    private static function renameKey(array $presets, string $from, string $to): array
    {
        $renamed = [];
        foreach ($presets as $field => $value) {
            $renamed[$field === $from ? $to : $field] = $value;
        }

        return $renamed;
    }
}
