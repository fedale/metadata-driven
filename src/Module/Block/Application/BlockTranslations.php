<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Model\BlockDefinition;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Shared\Transaction\TransactionRunner;

/**
 * Keeps the translations of a block's texts with them while it is written: removed with a text it no
 * longer has, moved with an item whose target is renamed.
 */
final readonly class BlockTranslations
{
    public function __construct(
        private WorkspaceBlocks $blocks,
        private MetadataManagerInterface $metadata,
        private MetadataTranslationsInterface $translations,
        private TransactionRunner $transactions,
    ) {
    }

    /**
     * @param Block|null       $new     null when it is deleted
     * @param \Closure(): void $write   writes the change itself
     * @param bool             $renamed whether the items are the same, in the same places, and only the
     *                                  names of what they open may differ
     */
    public function during(Block $old, ?Block $new, \Closure $write, bool $renamed = false): void
    {
        $moves = $this->moves($old->name, $this->blocks->definition($old), null === $new ? null : $this->blocks->definition($new), $renamed);
        $this->transactions->run(function () use ($moves, $write): void {
            $texts = [];
            // A key is only known while its text is there: taken away before the change, given back after.
            foreach ([] === $moves ? [] : \array_slice($this->translations->locales(), 1) as $locale) {
                foreach ($this->translations->entries($locale) as $entry) {
                    if (null !== $entry->translation && \array_key_exists($entry->key, $moves)) {
                        $texts[] = [$locale, $moves[$entry->key], $entry->translation];
                        $this->metadata->translate($locale, $entry->key, null);
                    }
                }
            }
            $write();
            foreach ($texts as [$locale, $key, $text]) {
                if (null !== $key) {
                    $this->metadata->translate($locale, $key, $text);
                }
            }
        });
    }

    /**
     * The keys that change: old key => new key, null for a text no longer there.
     *
     * @return array<string, string|null>
     */
    private function moves(string $name, ?BlockDefinition $old, ?BlockDefinition $new, bool $renamed): array
    {
        if (null === $old) {
            return [];
        }
        $after = null === $new ? [] : BlockTexts::of($name, $new);
        $moves = array_map(static fn (): ?string => null, array_diff_key(BlockTexts::of($name, $old), $after));
        foreach ($renamed ? $old->items : [] as $i => $item) {
            $key = BlockTexts::itemKey($name, $item);
            if (\array_key_exists($key, $moves) && isset($new->items[$i])) {
                $moves[$key] = BlockTexts::itemKey($name, $new->items[$i]);
            }
        }

        return $moves;
    }
}
