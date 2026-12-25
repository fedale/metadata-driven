<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Metadata\Contract\Dto\TranslationKey;
use App\Module\Metadata\Contract\LocalizedTextsInterface;

/**
 * The texts of a dashboard its readers may see in their language: its label, its description, the
 * labels of its filters and tiles.
 *
 * A filter's key has its name. A tile has none, and its place changes: its key is its label in
 * lowercase words, so two tiles of one label have one translation.
 */
final readonly class DashboardTexts
{
    private const int MAX_TILE_KEY = 60;

    public function __construct(
        private LocalizedTextsInterface $texts,
    ) {
    }

    /**
     * @return array<string, string> key => text as written
     */
    public static function of(string $name, DashboardDefinition $definition): array
    {
        $texts = [TranslationKey::dashboard($name, 'label') => $definition->label];
        if (null !== $definition->description) {
            $texts[TranslationKey::dashboard($name, 'description')] = $definition->description;
        }
        foreach ($definition->filters as $filter) {
            $texts[TranslationKey::dashboard($name, 'filter', $filter->name)] = $filter->label;
        }
        foreach (self::tileKeys($name, $definition) as $i => $key) {
            $texts[$key] = $definition->tiles[$i]->label;
        }

        return $texts;
    }

    /**
     * @return list<string> the key of each tile's label, in their order
     */
    public static function tileKeys(string $name, DashboardDefinition $definition): array
    {
        $labels = [];
        $keys = [];
        foreach ($definition->tiles as $tile) {
            $key = self::words($tile->label);
            // Another label of the same words ("Won!" and "Won?"), or one without any.
            if ('' === $key || ($labels[$key] ?? $tile->label) !== $tile->label) {
                $key = trim($key.'_'.hash('crc32b', $tile->label), '_');
            }
            $labels[$key] = $tile->label;
            $keys[] = TranslationKey::dashboard($name, 'tile', $key);
        }

        return $keys;
    }

    /**
     * The dashboard in the user's language.
     */
    public function localized(string $name, DashboardDefinition $definition): DashboardDefinition
    {
        $text = $this->texts->text(...);
        $keys = self::tileKeys($name, $definition);

        return new DashboardDefinition(
            $text(TranslationKey::dashboard($name, 'label'), $definition->label),
            null === $definition->description ? null : $text(TranslationKey::dashboard($name, 'description'), $definition->description),
            $definition->roles,
            array_map(static fn (TileDefinition $tile, string $key): TileDefinition => $tile->labelled($text($key, $tile->label)), $definition->tiles, $keys),
            array_map(static fn (PageFilter $filter): PageFilter => $filter->labelled($text(TranslationKey::dashboard($name, 'filter', $filter->name), $filter->label)), $definition->filters),
            $definition->refresh,
        );
    }

    private static function words(string $label): string
    {
        // Not iconv's transliteration: it changes with the server's locale, and the key with it.
        $decomposed = \Normalizer::normalize($label, \Normalizer::FORM_D);
        $plain = (string) preg_replace('/\p{Mn}+/u', '', \is_string($decomposed) ? $decomposed : $label);

        return trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($plain)), '_'), 0, self::MAX_TILE_KEY), '_');
    }
}
