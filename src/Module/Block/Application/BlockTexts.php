<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Model\BlockDefinition;
use App\Module\Block\Domain\Model\BlockItem;
use App\Module\Block\Domain\Model\BlockType;
use App\Module\Metadata\Contract\Dto\TranslationKey;
use App\Module\Metadata\Contract\LocalizedTextsInterface;

/**
 * The texts of a block its readers may see in their language: its label, a text's text, the labels
 * its items have of their own (the others are their targets', translated where those are).
 */
final readonly class BlockTexts
{
    public function __construct(
        private LocalizedTextsInterface $texts,
    ) {
    }

    /**
     * @return array<string, string> key => text as written
     */
    public static function of(string $name, BlockDefinition $definition): array
    {
        $texts = [TranslationKey::block($name, 'label') => $definition->label];
        if (BlockType::Text === $definition->type) {
            $texts[TranslationKey::block($name, 'text')] = $definition->text;
        }
        foreach ($definition->items as $item) {
            if (null !== $item->label) {
                $texts[self::itemKey($name, $item)] = $item->label;
            }
        }

        return $texts;
    }

    /** By what it opens, once in a menu: the key stays when the item is moved or given another label. */
    public static function itemKey(string $name, BlockItem $item): string
    {
        return TranslationKey::block($name, 'item', $item->kind->value, TargetKind::Url === $item->kind ? hash('xxh64', $item->target) : $item->target);
    }

    /**
     * The block in the user's language.
     */
    public function localized(string $name, BlockDefinition $definition): BlockDefinition
    {
        return new BlockDefinition(
            $definition->type,
            $this->texts->text(TranslationKey::block($name, 'label'), $definition->label),
            $definition->visibleTo,
            $definition->folds,
            array_map(fn (BlockItem $item): BlockItem => null === $item->label ? $item : new BlockItem($item->kind, $item->target, $this->texts->text(self::itemKey($name, $item), $item->label), $item->visibleTo), $definition->items),
            '' === $definition->text ? '' : $this->texts->text(TranslationKey::block($name, 'text'), $definition->text),
            $definition->dashboard,
            $definition->tile,
        );
    }
}
