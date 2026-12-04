<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;

/**
 * The names the app will give a package's objects and fields, by id: inside the app items
 * point at each other by name. The ids of the packages it requires resolve to the names their
 * items have here now (RequiredItems); the checker has made sure the two sets of ids differ.
 *
 * @internal used by PackageInstaller, on a package the checker has validated
 */
final class PackageNames
{
    /** @var array<string, string> object id => name */
    private array $objects = [];

    /** @var array<string, string> field id => name */
    private array $fields = [];

    /** @var array<string, string> field id => the id of its object */
    private array $fieldObjects = [];

    /** @var array<string, string> workflow id => name */
    private array $workflows = [];

    public function __construct(
        Package $package,
        private readonly RequiredItems $required = new RequiredItems(),
    ) {
        foreach ($package->documentsOf(DocumentKind::Object) as $object) {
            $this->objects[$object->id] = \is_string($object->spec['name'] ?? null) ? $object->spec['name'] : '';
            foreach (\is_array($object->spec['fields'] ?? null) ? $object->spec['fields'] : [] as $field) {
                if (\is_array($field) && \is_string($field['id'] ?? null) && \is_string($field['name'] ?? null)) {
                    $this->fields[$field['id']] = $field['name'];
                    $this->fieldObjects[$field['id']] = $object->id;
                }
            }
        }
        foreach ($package->documentsOf(DocumentKind::Workflow) as $workflow) {
            $this->workflows[$workflow->id] = \is_string($workflow->spec['name'] ?? null) ? $workflow->spec['name'] : '';
        }
    }

    public function workflow(string $id): string
    {
        return $this->workflows[$id] ?? $this->required->workflow($id) ?? throw new \LogicException(\sprintf('No workflow has the id "%s": the package was not checked.', $id));
    }

    public function object(string $id): string
    {
        return $this->objects[$id] ?? $this->required->object($id) ?? throw new \LogicException(\sprintf('No object has the id "%s": the package was not checked.', $id));
    }

    public function field(string $id): string
    {
        return $this->fields[$id] ?? $this->required->field($id) ?? throw new \LogicException(\sprintf('No field has the id "%s": the package was not checked.', $id));
    }

    /**
     * A field's object's name and its own, of the package or of a package it requires.
     *
     * @return array{string, string}
     */
    public function fieldOf(string $id): array
    {
        if (isset($this->fieldObjects[$id])) {
            return [$this->object($this->fieldObjects[$id]), $this->fields[$id]];
        }

        return $this->required->fieldOf($id) ?? throw new \LogicException(\sprintf('No field has the id "%s": the package was not checked.', $id));
    }

    /**
     * Whether the id names a field of the package itself, not of a package it requires.
     */
    public function isOwnField(string $id): bool
    {
        return isset($this->fields[$id]);
    }
}
