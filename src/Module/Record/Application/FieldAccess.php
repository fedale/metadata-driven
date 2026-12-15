<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordScope;
use App\Module\Access\Contract\Policy\RecordScopeInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Shared\Message\Message;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Which fields of a record whoever reads or writes now may read and write (phase 1 of
 * docs/internal/field-permissions-plan.md): every field, unless restricted.
 *
 * A field restricted for reading takes its read permission, and so does a formula or a rollup
 * reading one (FieldDefinitionDto::$readGuards); a restricted field takes its write permission to
 * be written, and its read permission too when it is restricted for reading. With no one signed
 * in (a command, a workflow run after a write, a package install), nothing is restricted, as no
 * record permission is checked either. "Whoever" is the user, or whom a workflow or an import
 * acts as: the token is read per call, never kept (the service lives across requests in a
 * worker). Within asRole(), a workflow's step acting as a role, the role's permissions decide
 * instead, whoever is signed in or no one.
 *
 * The record pipeline itself reads and writes whole records (the conditions, the validation,
 * the workflows run after a write need every value): the fields are taken out where a record
 * leaves it for a user (RecordManager's reads, the grid), and the unwritable ones refused where
 * a user's input enters it.
 */
final class FieldAccess implements FieldAccessInterface
{
    /** The role a workflow's step acts as, while it runs (asRole()). */
    private ?string $role = null;

    public function __construct(
        private readonly AccessCheckerInterface $access,
        private readonly Security $security,
        private readonly RecordScopeInterface $scopes,
    ) {
    }

    public function canRead(ObjectDefinitionDto $object, FieldDefinitionDto $field): bool
    {
        if (!$this->restrictionLetsRead($field)) {
            return false;
        }
        // No row to read at all is the object's gate, checked by whoever reads (canRecords()):
        // a field list says nothing then, and a record just created still comes back whole.
        $scope = $this->scope($object, RecordAction::Read);

        return !$scope->reachesRows || $scope->allowsField($field->name);
    }

    public function canWrite(ObjectDefinitionDto $object, FieldDefinitionDto $field, ?bool $creating = null): bool
    {
        if (!$this->restrictionLetsWrite($object, $field)) {
            return false;
        }
        // The fields lists of the write policies, any role's: which role's applies is told by the
        // record written (RecordWritePolicies, on the write). An action with no row to reach is
        // the object's gate, the callers'.
        $reaching = false;
        foreach (null === $creating ? [RecordAction::Create, RecordAction::Update] : [$creating ? RecordAction::Create : RecordAction::Update] as $action) {
            $scope = $this->scope($object, $action);
            if (!$scope->reachesRows) {
                continue;
            }
            $reaching = true;
            if (!$scope->conditionsWrites()) {
                return true;
            }
            foreach ($scope->policies as $policy) {
                if (null === $policy->fields || \in_array($field->name, $policy->fields, true)) {
                    return true;
                }
            }
        }

        return !$reaching;
    }

    public function scope(ObjectDefinitionDto $object, RecordAction $action): RecordScope
    {
        if (null !== $this->role) {
            return $this->scopes->ofRole($this->role, $object->name, $action);
        }

        return null === $this->security->getUser() ? RecordScope::all() : $this->scopes->of($object->name, $action);
    }

    public function asRole(string $role, callable $work): mixed
    {
        [$previous, $this->role] = [$this->role, $role];
        try {
            return $work();
        } finally {
            $this->role = $previous;
        }
    }

    private function restrictionLetsWrite(ObjectDefinitionDto $object, FieldDefinitionDto $field): bool
    {
        if (!$field->isWriteRestricted() || $this->isSystem()) {
            return true;
        }

        // The restriction's read permission, not the read policy's list.
        return $this->holds($object->name, $field->name, FieldAction::Write) && $this->restrictionLetsRead($field);
    }

    private function restrictionLetsRead(FieldDefinitionDto $field): bool
    {
        if ([] === $field->readGuards || $this->isSystem()) {
            return true;
        }
        foreach ($field->readGuards as $guard) {
            [$objectName, $fieldName] = explode('.', $guard, 2);
            if (!$this->holds($objectName, $fieldName, FieldAction::Read)) {
                return false;
            }
        }

        return true;
    }

    /** No one signed in and no role acted as: nothing is restricted. */
    private function isSystem(): bool
    {
        return null === $this->role && null === $this->security->getUser();
    }

    private function holds(string $objectName, string $fieldName, FieldAction $action): bool
    {
        return null === $this->role
            ? $this->access->canField($objectName, $fieldName, $action)
            : $this->access->roleGives($this->role, Permissions::field($objectName, $fieldName, $action));
    }

    /**
     * The record as the user may see it: the fields they may not read left out, as a password
     * is (RecordOutput::get() answers null for them), and the junction rows of a many-to-many
     * field they may not read. The rows' own fields are their object's: the caller, who knows
     * the junction, takes them out (RecordManager).
     */
    public function readable(ObjectDefinitionDto $object, RecordOutput $record): RecordOutput
    {
        $hidden = $this->unreadable($object);
        if ([] === $hidden) {
            return $record;
        }

        return new RecordOutput($record->id, $record->objectName, array_diff_key($record->values, $hidden), $record->createdAt, $record->updatedAt, array_diff_key($record->rows, $hidden));
    }

    /**
     * @return array<string, true> the fields of the object the user may not read, by name
     */
    public function unreadable(ObjectDefinitionDto $object): array
    {
        $hidden = [];
        foreach ($object->fields as $name => $field) {
            if (!$this->canRead($object, $field)) {
                $hidden[$name] = true;
            }
        }

        return $hidden;
    }

    /**
     * The errors of an input naming fields the user may not write, by field: refused by name
     * rather than left out, so that nobody believes a value was saved.
     *
     * @return array<string, list<Message>>
     */
    public function writeErrors(ObjectDefinitionDto $object, RecordInput $input): array
    {
        $errors = [];
        foreach ($object->fields as $name => $field) {
            // The restriction only: the policies' lists are checked on the fields an input changes
            // (RecordWritePolicies), as a form or an API client sends unchanged ones too.
            if ($input->has($name) && !$this->restrictionLetsWrite($object, $field)) {
                $errors[$name][] = new Message('record.value.restricted', 'You may not change this field.');
            }
        }

        return $errors;
    }
}
