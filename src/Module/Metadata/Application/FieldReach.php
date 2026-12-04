<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application;

/**
 * The fields reading a field reaches: the field itself and, through formulas and rollups, every
 * field they read, of their own object or of another one, transitively. What a restriction for
 * reading of any of them covers (docs/internal/field-permissions-plan.md, decision 4).
 */
final class FieldReach
{
    /**
     * @param \Closure(string, string): ?list<string> $references the fields a field reads, as
     *                                                            computedReferences() of the
     *                                                            field types' catalog; null for
     *                                                            a field not to follow
     *
     * @return list<string> "<object>.<field>", the field first; a field not found is not listed
     */
    public function of(string $objectName, string $fieldName, \Closure $references): array
    {
        $reached = [];
        $pending = [[$objectName, $fieldName]];
        while ([] !== $pending) {
            [$object, $name] = array_pop($pending);
            $key = $object.'.'.$name;
            // A cycle the formulas' own checks refuse: each field once.
            if (isset($reached[$key])) {
                continue;
            }
            $read = $references($object, $name);
            if (null === $read) {
                continue;
            }
            $reached[$key] = true;
            foreach ($read as $reference) {
                $pending[] = str_contains($reference, '.') ? explode('.', $reference, 2) : [$object, $reference];
            }
        }

        return array_keys($reached);
    }
}
