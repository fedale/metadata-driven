<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\TranslationKey;

/**
 * What the blocks name, by name here and by id in a package: what the items of a menu open, the
 * dashboard of a tile, the roles and the rights that say who sees them. A page of the application
 * and a permission of its own have one name everywhere, and an address is an address; so are the
 * blocks a {block:name} token places, whose names never change.
 */
final readonly class BlockNames
{
    /** What an item may open that a package names by id. */
    private const array OPENED = ['object', 'view', 'form', 'dashboard'];

    /** @var array<string, array<string, string>> kind => name => id */
    private array $ids;

    /**
     * @param array<string, array<string, string>> $names kind (object, field, view, form, dashboard, role) => id => name;
     *                                                    a field's and a view's after their object's: "deal.value"
     */
    public function __construct(
        private array $names,
    ) {
        $this->ids = array_map(array_flip(...), $names);
    }

    /**
     * @return array<string, array<string, string>> kind => id => name
     */
    public function all(): array
    {
        return $this->names;
    }

    /**
     * @param array<string, array<string, string>> $names as the constructor's, before those here
     */
    public function with(array $names): self
    {
        foreach ($this->names as $kind => $known) {
            $names[$kind] = ($names[$kind] ?? []) + $known;
        }

        return new self($names);
    }

    /**
     * A definition as the app takes it, from the package's.
     *
     * @param array<mixed> $definition
     *
     * @return array<string, mixed>
     */
    public function toNames(array $definition): array
    {
        return self::map($definition, $this->name(...), function (mixed $holdable): mixed {
            if (\is_string($holdable)) {
                return $this->name('role', $holdable);
            }
            $holdable = \is_array($holdable) ? $holdable : [];
            $action = \is_string($holdable['action'] ?? null) ? $holdable['action'] : '';
            if (\is_string($holdable['object'] ?? null)) {
                return Permissions::record($this->name('object', $holdable['object']), RecordAction::from($action));
            }
            if (\is_string($holdable['field'] ?? null)) {
                [$object, $field] = explode('.', $this->name('field', $holdable['field']), 2) + [1 => ''];

                return Permissions::field($object, $field, FieldAction::from($action));
            }

            return $holdable['permission'] ?? null;
        });
    }

    /**
     * A definition as a package writes it, from the app's.
     *
     * @param array<mixed>                            $definition
     * @param (\Closure(string, string): string)|null $unknown    the id of what has none, by its kind and name; "local:<name>" when null
     *
     * @return array<string, mixed>
     */
    public function toIds(array $definition, ?\Closure $unknown = null): array
    {
        $unknown ??= static fn (string $kind, string $name): string => ItemReferences::LOCAL.$name;
        $id = fn (string $kind, string $name): string => $this->ids[$kind][$name] ?? $unknown($kind, $name);

        return self::map($definition, $id, static function (mixed $holdable) use ($id): mixed {
            if (!\is_string($holdable)) {
                return $holdable;
            }
            if (null !== $record = Permissions::recordOf($holdable)) {
                return ['object' => $id('object', $record[0]), 'action' => $record[1]->value];
            }
            if (null !== $field = Permissions::fieldOf($holdable)) {
                return ['field' => $id('field', $field[0].'.'.$field[1]), 'action' => $field[2]->value];
            }
            if (null !== $workflow = Permissions::workflowOf($holdable)) {
                // No package can say it: its permission is made with the role that has it, or later.
                return ['permission' => $id('workflow', $workflow)];
            }

            return str_starts_with($holdable, 'ROLE_') ? $id('role', $holdable) : ['permission' => $holdable];
        });
    }

    /**
     * The key of a translation as the app has it, from the package's, where what an item opens is
     * named by id. One of anything but a block stays as it is.
     */
    public function keyToName(string $key): string
    {
        return self::mapKey($key, $this->name(...));
    }

    /** Whether what the key names, if it is of an item of a block, is known here. */
    public function knowsKey(string $key): bool
    {
        $known = true;
        self::mapKey($key, function (string $kind, string $id) use (&$known): string {
            $known = isset($this->names[$kind][$id]);

            return $id;
        });

        return $known;
    }

    public function keyToId(string $key): string
    {
        return self::mapKey($key, fn (string $kind, string $name): string => $this->ids[$kind][$name] ?? ItemReferences::LOCAL.$name);
    }

    private function name(string $kind, string $id): string
    {
        return $this->names[$kind][$id] ?? throw new \LogicException(\sprintf('No %s has the id "%s".', $kind, $id));
    }

    /**
     * @param array<mixed>                     $definition
     * @param \Closure(string, string): string $target
     * @param \Closure(mixed): mixed           $holdable
     *
     * @return array<string, mixed>
     */
    private static function map(array $definition, \Closure $target, \Closure $holdable): array
    {
        $seenBy = static function (array $data) use ($holdable): array {
            if (\is_array($data['visible_to'] ?? null)) {
                $data['visible_to'] = array_map($holdable, $data['visible_to']);
            }

            return $data;
        };
        $mapped = $seenBy($definition);
        if (\is_string($mapped['dashboard'] ?? null)) {
            $mapped['dashboard'] = $target('dashboard', $mapped['dashboard']);
        }
        if (\is_array($mapped['items'] ?? null)) {
            $mapped['items'] = array_map(static function (mixed $item) use ($target, $seenBy): mixed {
                if (!\is_array($item)) {
                    return $item;
                }
                foreach (self::OPENED as $kind) {
                    if (\is_string($item[$kind] ?? null)) {
                        $item[$kind] = $target($kind, $item[$kind]);
                    }
                }

                return $seenBy($item);
            }, $mapped['items']);
        }

        return array_combine(array_map(strval(...), array_keys($mapped)), array_values($mapped));
    }

    /**
     * "block.<name>.item.<kind>.<what it opens>", with the last part mapped.
     *
     * @param \Closure(string, string): string $target
     */
    private static function mapKey(string $key, \Closure $target): string
    {
        $parts = explode('.', $key, 5);
        if (5 !== \count($parts) || 'block' !== $parts[0] || 'item' !== $parts[2] || !\in_array($parts[3], self::OPENED, true)) {
            return $key;
        }

        return TranslationKey::block($parts[1], 'item', $parts[3], $target($parts[3], $parts[4]));
    }
}
