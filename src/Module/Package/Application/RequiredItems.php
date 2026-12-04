<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

/**
 * The objects, fields, workflows and roles of the packages another one requires, as this instance holds them
 * now: their ids (from core.package_item) and their current names. A requiring package names
 * them by id; the app, by name. Resolved through the recorded items, never by name, so a
 * required object renamed since its install keeps every reference to it.
 */
final readonly class RequiredItems
{
    /**
     * @param array<string, string>                $objects       object id => name
     * @param array<string, array{string, string}> $fields        field id => [object name, field name]
     * @param array<string, string>                $workflows     workflow id => name
     * @param array<string, string>                $workflowUuids workflow id => its id in the app (its run permission's)
     * @param array<string, string>                $roles         role id => name
     */
    public function __construct(
        private array $objects = [],
        private array $fields = [],
        private array $workflows = [],
        private array $workflowUuids = [],
        private array $roles = [],
    ) {
    }

    /** The workflow's id in the app, which its run permission names. */
    public function workflowUuid(string $id): ?string
    {
        return $this->workflowUuids[$id] ?? null;
    }

    /**
     * @return array<string, string> workflow id in the app => id
     */
    public function workflowIdsByUuid(): array
    {
        return array_flip($this->workflowUuids);
    }

    public function role(string $id): ?string
    {
        return $this->roles[$id] ?? null;
    }

    /**
     * @return array<string, string> role name => id
     */
    public function roleIds(): array
    {
        return array_flip($this->roles);
    }

    public function workflow(string $id): ?string
    {
        return $this->workflows[$id] ?? null;
    }

    /**
     * @return array<string, string> workflow name => id
     */
    public function workflowIds(): array
    {
        return array_flip($this->workflows);
    }

    public function object(string $id): ?string
    {
        return $this->objects[$id] ?? null;
    }

    public function field(string $id): ?string
    {
        return ($this->fields[$id] ?? null)[1] ?? null;
    }

    /**
     * @return array{string, string}|null the field's object's name and its own
     */
    public function fieldOf(string $id): ?array
    {
        return $this->fields[$id] ?? null;
    }

    /**
     * @return array<string, string> object name => id
     */
    public function objectIds(): array
    {
        return array_flip($this->objects);
    }

    /**
     * @return array<string, array<string, string>> object name => field name => id
     */
    public function fieldIds(): array
    {
        $ids = [];
        foreach ($this->fields as $id => [$object, $field]) {
            $ids[$object][$field] = $id;
        }

        return $ids;
    }
}
