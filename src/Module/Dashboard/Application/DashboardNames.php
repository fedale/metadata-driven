<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

/**
 * Where a dashboard's data name objects, fields and roles, to find and rename them. It walks the
 * data as written, not the definition: a rename then changes the names alone.
 */
final class DashboardNames
{
    /**
     * @param array<mixed>                      $data
     * @param \Closure(string): string          $object the object's new name, or its own
     * @param \Closure(string, string): string  $field  the field's new name, or its own; given the
     *                                                  object by its name in the data
     * @param \Closure(string, string): ?string $target the object a relation field points at, for a
     *                                                  field named through it ("customer.city")
     *
     * @return array<mixed>
     */
    public static function map(array $data, \Closure $object, \Closure $field, \Closure $target): array
    {
        $path = static function (string $of, string $value) use ($field, $target): string {
            $parts = explode('.', $value, 2);
            if (!isset($parts[1])) {
                return $field($of, $value);
            }
            $pointedAt = $target($of, $parts[0]);

            return $field($of, $parts[0]).'.'.(null === $pointedAt ? $parts[1] : $field($pointedAt, $parts[1]));
        };

        $filters = \is_array($data['filters'] ?? null) ? $data['filters'] : [];
        foreach ($filters as $i => $filter) {
            if (!\is_array($filter)) {
                continue;
            }
            $filter = self::in($filter, 'object', $object);
            if (\is_array($filter['fields'] ?? null)) {
                $fields = [];
                foreach ($filter['fields'] as $of => $name) {
                    $fields[$object((string) $of)] = \is_string($name) ? $path((string) $of, $name) : $name;
                }
                $filter['fields'] = $fields;
            }
            $filters[$i] = $filter;
        }
        if ([] !== $filters) {
            $data['filters'] = $filters;
        }

        $tiles = \is_array($data['tiles'] ?? null) ? $data['tiles'] : [];
        foreach ($tiles as $i => $tile) {
            if (!\is_array($tile) || !\is_string($tile['object'] ?? null)) {
                continue;
            }
            $of = $tile['object'];
            $name = static fn (string $value): string => $field($of, $value);
            $named = static fn (string $value): string => $path($of, $value);
            // "sum.amount": the field after the dot; "count" has none.
            $value = static function (string $value) use ($name): string {
                $parts = explode('.', $value, 2);

                return isset($parts[1]) ? $parts[0].'.'.$name($parts[1]) : $value;
            };

            $tile['object'] = $object($of);
            if (\is_array($tile['filters'] ?? null)) {
                $tile['filters'] = array_map(static fn (mixed $filter): mixed => \is_array($filter) ? self::in($filter, 'field', $named) : $filter, $tile['filters']);
            }
            foreach (['value' => $value, 'group_by' => $named, 'split_by' => $named, 'values' => $value, 'fields' => $name] as $key => $rename) {
                $tile = self::in($tile, $key, $rename);
            }
            // The records sort on a field, a table on "group", "count" or a value; descending with "-".
            $sort = 'records' === ($tile['type'] ?? null) ? $name : $value;
            $tiles[$i] = self::in($tile, 'sort', static fn (string $text): string => str_starts_with($text, '-') ? '-'.$sort(substr($text, 1)) : $sort($text));
        }

        if ([] !== $tiles) {
            $data['tiles'] = $tiles;
        }

        return $data;
    }

    /**
     * The data with the text under a key renamed, or each of the texts of a list.
     *
     * @param array<mixed>             $data
     * @param \Closure(string): string $rename
     *
     * @return array<mixed>
     */
    private static function in(array $data, string $key, \Closure $rename): array
    {
        if (isset($data[$key])) {
            $text = static fn (mixed $value): mixed => \is_string($value) ? $rename($value) : $value;
            $data[$key] = \is_array($data[$key]) ? array_map($text, $data[$key]) : $text($data[$key]);
        }

        return $data;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function renameRole(array $data, string $role, string $newName): array
    {
        if (\is_array($data['roles'] ?? null)) {
            $data['roles'] = array_map(static fn (mixed $name): mixed => $role === $name ? $newName : $name, $data['roles']);
        }

        return $data;
    }
}
