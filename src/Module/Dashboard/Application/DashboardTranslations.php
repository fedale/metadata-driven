<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Metadata\Contract\Dto\TranslationKey;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Shared\Transaction\TransactionRunner;

/**
 * Keeps the translations of a dashboard's texts with them while it is written: moved with its
 * name, removed with a text it no longer has.
 */
final readonly class DashboardTranslations
{
    public function __construct(
        private Dashboards $dashboards,
        private MetadataManagerInterface $metadata,
        private MetadataTranslationsInterface $translations,
        private TransactionRunner $transactions,
    ) {
    }

    /**
     * @param Dashboard|null   $new      null when it is deleted
     * @param \Closure(): void $write    writes the change itself
     * @param bool             $reworded whether a tile whose label alone changed, in its place, keeps
     *                                   its translations, as a field relabelled does
     */
    public function during(Dashboard $old, ?Dashboard $new, \Closure $write, bool $reworded = false): void
    {
        $moves = $this->moves($old, $new, $reworded);
        $this->transactions->run(function () use ($moves, $write): void {
            $texts = [];
            // A key is only known while its text is there: taken away before the change, given back after.
            foreach ([] === $moves ? [] : array_slice($this->translations->locales(), 1) as $locale) {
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
    private function moves(Dashboard $old, ?Dashboard $new, bool $reworded): array
    {
        $definition = $this->dashboards->definition($old);
        $before = array_keys(DashboardTexts::of($old->name, $definition));
        if (null === $new) {
            return array_fill_keys($before, null);
        }
        $newDefinition = $this->dashboards->definition($new);
        $after = array_fill_keys(array_keys(DashboardTexts::of($new->name, $newDefinition)), true);
        $places = [];
        if ($reworded) {
            $tiles = DashboardTexts::tileKeys($new->name, $newDefinition);
            foreach (DashboardTexts::tileKeys($old->name, $definition) as $i => $key) {
                $places[$key] = $tiles[$i] ?? null;
            }
        }
        $prefix = TranslationKey::dashboard($old->name);
        $moves = [];
        foreach ($before as $key) {
            $same = TranslationKey::dashboard($new->name).substr($key, \strlen($prefix));
            $place = $places[$key] ?? null;
            // The place of a tile moved there from elsewhere is that tile's.
            $moves[$key] = isset($after[$same]) ? $same : (null !== $place && !\in_array($place, $before, true) ? $place : null);
        }

        return array_filter($moves, static fn (?string $to, string $from): bool => $to !== $from, \ARRAY_FILTER_USE_BOTH);
    }
}
