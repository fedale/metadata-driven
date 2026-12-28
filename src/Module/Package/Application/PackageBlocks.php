<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\Block\Contract\Dto\BlockSource;
use App\Module\Block\Contract\PackagedBlocksInterface;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Model\PackageItem;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;

/**
 * The names here, and the ids in a package, of what the blocks of packages name (BlockNames).
 */
final readonly class PackageBlocks
{
    public function __construct(
        private PackageItemRepository $items,
        private MetadataRegistryInterface $metadata,
        private WorkspaceDashboardsInterface $dashboards,
        private PackagedBlocksInterface $blocks,
    ) {
    }

    /**
     * The items of the packages given, as they are named here now, and those just created.
     *
     * @param list<string>      $packages
     * @param list<PackageItem> $created  not recorded yet; a role renamed is among them
     */
    public function names(array $packages, array $created = []): BlockNames
    {
        $ids = [];
        foreach ([...array_merge(...array_map($this->items->itemsOf(...), $packages)), ...$created] as $item) {
            $ids[$item->getKind()->value][$item->getLocalId()] = $item->getItemId();
        }
        $names = ['role' => array_flip($ids[ItemKind::Role->value] ?? [])];
        foreach ($this->metadata->allObjects() as $object) {
            foreach ([
                ItemKind::Object->value => [$object->id => $object->name],
                ItemKind::Field->value => array_column(array_map(static fn (FieldDefinitionDto $field): array => [$field->id, $object->name.'.'.$field->name], $object->fields), 1, 0),
                ItemKind::View->value => array_column(array_map(static fn (ViewDefinitionDto $view): array => [$view->id, $object->name.'.'.$view->name], array_filter($object->views, static fn (ViewDefinitionDto $view): bool => ViewKind::Grid === $view->kind)), 1, 0),
            ] as $kind => $local) {
                foreach ($local as $localId => $name) {
                    $id = $ids[$kind][$localId] ?? null;
                    if (null !== $id) {
                        $names[$kind][$id] = $name;
                    }
                }
            }
        }
        foreach ($this->metadata->allForms() as $form) {
            if (isset($ids[ItemKind::Form->value][$form->id])) {
                $names['form'][$ids[ItemKind::Form->value][$form->id]] = $form->name;
            }
        }
        foreach ([] === ($ids[ItemKind::Dashboard->value] ?? []) ? [] : $this->dashboards->all() as $id => $dashboard) {
            if (isset($ids[ItemKind::Dashboard->value][$id])) {
                $names['dashboard'][$ids[ItemKind::Dashboard->value][$id]] = $dashboard->name;
            }
        }

        return new BlockNames($names);
    }

    /**
     * The blocks here among the ids given.
     *
     * @param array<string, string> $owned id here => id in the package
     *
     * @return array<string, BlockSource> by id here
     */
    public function owned(array $owned): array
    {
        return [] === $owned ? [] : array_intersect_key($this->blocks->all(), $owned);
    }

    public static function document(BlockSource $block, string $id, BlockNames $names): Document
    {
        return new Document(DocumentKind::Block, $id, ['name' => $block->name, 'definition' => $names->toIds($block->definition)], \sprintf('blocks/%s.yaml', $block->name));
    }
}
