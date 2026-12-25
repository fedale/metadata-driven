<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

/**
 * What a dashboard's definition names that a package names by id: the object of each tile and of
 * each filter, those a filter's fields are of, the roles that see it. Its fields stay named by
 * name, within their object, as a workflow's.
 */
final class DashboardReferences
{
    /**
     * The definition with each object and each role mapped: names to ids, or back.
     *
     * @param array<mixed>             $definition
     * @param \Closure(string): string $object
     * @param \Closure(string): string $role
     *
     * @return array<string, mixed>
     */
    public static function map(array $definition, \Closure $object, \Closure $role): array
    {
        $mapped = array_combine(array_map(strval(...), array_keys($definition)), array_values($definition));
        if (\is_array($mapped['roles'] ?? null)) {
            $mapped['roles'] = array_map(static fn (mixed $name): mixed => \is_string($name) ? $role($name) : $name, $mapped['roles']);
        }
        foreach (['filters', 'tiles'] as $list) {
            if (!\is_array($mapped[$list] ?? null)) {
                continue;
            }
            $mapped[$list] = array_map(static function (mixed $entry) use ($list, $object): mixed {
                if (!\is_array($entry)) {
                    return $entry;
                }
                if (\is_string($entry['object'] ?? null)) {
                    $entry['object'] = $object($entry['object']);
                }
                if ('filters' === $list && \is_array($entry['fields'] ?? null)) {
                    $fields = [];
                    foreach ($entry['fields'] as $of => $field) {
                        $fields[$object((string) $of)] = $field;
                    }
                    $entry['fields'] = $fields;
                }

                return $entry;
            }, $mapped[$list]);
        }

        return $mapped;
    }

    /**
     * The objects and the roles a definition names, as written.
     *
     * @param array<mixed> $definition
     *
     * @return array{objects: list<string>, roles: list<string>}
     */
    public static function of(array $definition): array
    {
        $found = ['objects' => [], 'roles' => []];
        self::map(
            $definition,
            static function (string $name) use (&$found): string {
                $found['objects'][] = $name;

                return $name;
            },
            static function (string $name) use (&$found): string {
                $found['roles'][] = $name;

                return $name;
            },
        );

        return ['objects' => array_values(array_unique($found['objects'])), 'roles' => array_values(array_unique($found['roles']))];
    }
}
