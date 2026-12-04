<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application;

use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Domain\Model\ObjectDefinition;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;

/**
 * The label fields that would read a field restricted for reading, directly or through formulas
 * and rollups (FieldReach), after a change to the metadata: a label names a record wherever a
 * relation points at it, so everyone reading its object must read it
 * (docs/internal/field-permissions-plan.md, decision 5).
 *
 * A change is described before it is made (a label field chosen, a field's settings or
 * restriction changed), and only what it makes new is reported: a label that read a restricted
 * field already does not block an unrelated change.
 */
final class RestrictedLabels
{
    public function __construct(
        private readonly ObjectDefinitionRepository $objects,
        private readonly FieldReach $reach,
        private readonly FieldTypeCatalogInterface $fieldTypes,
    ) {
    }

    /**
     * @param array<string, string|null>           $labels       label fields about to be chosen, by object
     * @param array<string, array<string, mixed>>  $settings     settings about to be given, by "<object>.<field>"
     * @param array<string, FieldRestriction|null> $restrictions restrictions about to be set, by "<object>.<field>"
     *
     * @return array{object: string, label: string, restricted: string}|null the first label field the change makes
     *                                                                       read a field restricted for reading
     *                                                                       ("<object>.<field>")
     */
    public function newlyRestricted(array $labels = [], array $settings = [], array $restrictions = []): ?array
    {
        $objects = [];
        foreach ($this->objects->findAll() as $object) {
            if ($object->isActive()) {
                $objects[$object->getName()] = $object;
            }
        }
        $before = $this->restricted($objects, [], [], []);
        foreach ($this->restricted($objects, $labels, $settings, $restrictions) as $key => $found) {
            if (!isset($before[$key])) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<string, ObjectDefinition>      $objects
     * @param array<string, string|null>           $labels
     * @param array<string, array<string, mixed>>  $settings
     * @param array<string, FieldRestriction|null> $restrictions
     *
     * @return array<string, array{object: string, label: string, restricted: string}> by "<object>|<label>|<restricted>"
     */
    private function restricted(array $objects, array $labels, array $settings, array $restrictions): array
    {
        $references = function (string $objectName, string $fieldName) use ($objects, $settings): ?array {
            $object = $objects[$objectName] ?? null;
            if (null === $object || !$object->hasField($fieldName)) {
                return null;
            }
            $field = $object->getField($fieldName);

            return $this->fieldTypes->computedReferences($objectName, $field->getType(), $settings[$objectName.'.'.$fieldName] ?? $field->getSettings());
        };
        $found = [];
        foreach ($objects as $name => $object) {
            $label = \array_key_exists($name, $labels) ? $labels[$name] : $object->getLabelField();
            if (null === $label || !$object->hasField($label)) {
                continue;
            }
            foreach ($this->reach->of($name, $label, $references) as $key) {
                [$objectName, $fieldName] = explode('.', $key, 2);
                $restriction = \array_key_exists($key, $restrictions) ? $restrictions[$key] : $objects[$objectName]->getField($fieldName)->getRestriction();
                if (FieldRestriction::Read === $restriction) {
                    $found[$name.'|'.$label.'|'.$key] = ['object' => $name, 'label' => $label, 'restricted' => $key];
                }
            }
        }

        return $found;
    }
}
