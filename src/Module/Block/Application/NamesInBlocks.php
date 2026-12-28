<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Access\Contract\Event\RoleRenamed;
use App\Module\Access\Contract\Permissions;
use App\Module\Block\Contract\DashboardNamesInterface;
use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Model\BlockItem;
use App\Module\Block\Domain\Repository\BlockRepository;
use App\Module\Metadata\Contract\MetadataDependentInterface;
use App\Module\Metadata\Contract\TranslatableTextsInterface;
use App\Shared\Message\Message;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * The blocks of the workspace, for the lifecycle of what they name: an object their items open, or a
 * view of it, can't be archived; a renamed object, role, dashboard or tile is renamed in them, in the
 * same transaction, and their texts are translated with the others'. A source is only written again when it
 * names the old name: its comments are then lost, as a form's are.
 *
 * A view, a form or a dashboard deleted takes its items away, as in the navigation. A deleted role
 * stays in "visible_to": taken out, the last one would show the block to every member.
 */
final readonly class NamesInBlocks implements MetadataDependentInterface, TranslatableTextsInterface, DashboardNamesInterface
{
    public function __construct(
        private BlockRepository $repository,
        private WorkspaceBlocks $blocks,
        private BlockTranslations $translations,
    ) {
    }

    public function usesOfObject(string $objectName): array
    {
        $uses = [];
        foreach ($this->repository->all() as $block) {
            $items = array_filter($this->blocks->definition($block)->items ?? [], static fn (BlockItem $item): bool => match ($item->kind) {
                TargetKind::Object => $objectName === $item->target,
                TargetKind::View => str_starts_with($item->target, $objectName.'.'),
                default => false,
            });
            if ([] !== $items) {
                $uses[] = new Message('block.uses', 'block "%block%" (%items%)', ['block' => $block->name, 'items' => implode(', ', array_map(static fn (BlockItem $item): string => $item->kind->value.' '.$item->target, $items))]);
            }
        }

        return $uses;
    }

    public function usesOfField(string $objectName, string $fieldName): array
    {
        return [];
    }

    public function objectRenamed(string $oldName, string $newName): array
    {
        return $this->rewrite(
            static function (array $item) use ($oldName, $newName): array {
                if ($oldName === ($item['object'] ?? null)) {
                    $item['object'] = $newName;
                } elseif (\is_string($item['view'] ?? null) && str_starts_with($item['view'], $oldName.'.')) {
                    $item['view'] = $newName.substr($item['view'], \strlen($oldName));
                }

                return $item;
            },
            static function (string $holdable) use ($oldName, $newName): string {
                if (null !== $record = Permissions::recordOf($holdable)) {
                    return $oldName === $record[0] ? Permissions::record($newName, $record[1]) : $holdable;
                }
                $field = Permissions::fieldOf($holdable);

                return null !== $field && $oldName === $field[0] ? Permissions::field($newName, $field[1], $field[2]) : $holdable;
            },
        );
    }

    public function fieldRenamed(string $objectName, string $oldName, string $newName): array
    {
        return $this->rewrite(static fn (array $item): array => $item, static function (string $holdable) use ($objectName, $oldName, $newName): string {
            $field = Permissions::fieldOf($holdable);

            return null !== $field && $objectName === $field[0] && $oldName === $field[1] ? Permissions::field($objectName, $newName, $field[2]) : $holdable;
        });
    }

    #[AsEventListener]
    public function onRoleRenamed(RoleRenamed $event): void
    {
        $this->rewrite(static fn (array $item): array => $item, static fn (string $holdable): string => $event->role === $holdable ? $event->newName : $holdable);
    }

    public function dashboardChanged(string $oldName, string $newName, array $tiles): void
    {
        if ($oldName === $newName && [] === $tiles) {
            return;
        }
        $this->rewrite(
            static fn (array $item): array => $oldName === ($item['dashboard'] ?? null) ? ['dashboard' => $newName] + $item : $item,
            static fn (string $holdable): string => $holdable,
            static function (array $data) use ($oldName, $newName, $tiles): array {
                if ('tile' === ($data['type'] ?? null) && $oldName === ($data['dashboard'] ?? null)) {
                    $data['dashboard'] = $newName;
                    if (\is_string($data['tile'] ?? null)) {
                        $data['tile'] = $tiles[$data['tile']] ?? $data['tile'];
                    }
                }

                return $data;
            },
        );
    }

    public function texts(): array
    {
        $texts = [];
        foreach ($this->repository->all() as $block) {
            $definition = $this->blocks->definition($block);
            foreach (null === $definition ? [] : BlockTexts::of($block->name, $definition) as $key => $text) {
                $texts[$key] = ['group' => 'Block '.$block->name, 'source' => $text];
            }
        }

        return $texts;
    }

    /**
     * @param \Closure(array<mixed>): array<mixed>        $items     an item, renamed
     * @param \Closure(string): string                    $visibleTo a role or a permission, renamed
     * @param (\Closure(array<mixed>): array<mixed>)|null $whole     the block itself, renamed
     *
     * @return list<Message> the blocks written again
     */
    private function rewrite(\Closure $items, \Closure $visibleTo, ?\Closure $whole = null): array
    {
        $renameHoldable = static function (array $data) use ($visibleTo): array {
            if (\is_array($data['visible_to'] ?? null)) {
                $data['visible_to'] = array_map(static fn (mixed $name): mixed => \is_string($name) ? $visibleTo($name) : $name, $data['visible_to']);
            }

            return $data;
        };
        $rewritten = [];
        foreach ($this->repository->all() as $block) {
            try {
                $data = BlockYaml::parse($block->source);
            } catch (ParseException) {
                continue;
            }
            if (!\is_array($data)) {
                continue;
            }
            $changed = $renameHoldable(null === $whole ? $data : $whole($data));
            if (\is_array($changed['items'] ?? null)) {
                $changed['items'] = array_map(static fn (mixed $item): mixed => \is_array($item) ? $renameHoldable($items($item)) : $item, $changed['items']);
            }
            if ($changed !== $data) {
                $new = $block->withSource(BlockYaml::dump($changed));
                $this->translations->during($block, $new, fn () => $this->repository->save($new), renamed: true);
                $rewritten[] = new Message('block.rewritten', 'block "%block%"', ['block' => $block->name]);
            }
        }

        return $rewritten;
    }
}
