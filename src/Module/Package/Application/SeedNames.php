<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;

/**
 * The names a seed calls its fields by, followed from a state of its object to another. A seed
 * names fields by name, and a rename, by a new version or by hand, changes the name and not the
 * field: two states are compared by the fields' ids.
 */
final class SeedNames
{
    /**
     * @return array<string, string|null> field name in $from => in $to; null when it has the field no more
     */
    public static function between(?Document $from, ?Document $to): array
    {
        $there = array_flip(self::ids($to));

        return array_map(static fn (string $id): ?string => $there[$id] ?? null, self::ids($from));
    }

    /**
     * A record under the other names. A name no field has stays; so does, with $keepGone, that
     * of a field gone, else left out.
     *
     * @param array<string, mixed>       $row
     * @param array<string, string|null> $names between()
     *
     * @return array<string, mixed>
     */
    public static function row(array $row, array $names, bool $keepGone = false): array
    {
        $renamed = $kept = [];
        foreach ($row as $name => $value) {
            $to = $names[$name] ?? null;
            if (null !== $to) {
                $renamed[$to] = $value;
            } elseif ($keepGone || !\array_key_exists($name, $names)) {
                $kept[$name] = $value;
            }
        }

        return $renamed + $kept;
    }

    public static function object(Package $package, mixed $id): ?Document
    {
        foreach ($package->documentsOf(DocumentKind::Object) as $object) {
            if ($object->id === $id) {
                return $object;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> field name => id
     */
    public static function ids(?Document $object): array
    {
        $fields = $object->spec['fields'] ?? null;
        $ids = [];
        foreach (\is_array($fields) ? $fields : [] as $field) {
            if (\is_array($field) && \is_string($field['name'] ?? null) && \is_string($field['id'] ?? null)) {
                $ids[$field['name']] = $field['id'];
            }
        }

        return $ids;
    }
}
