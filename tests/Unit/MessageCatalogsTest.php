<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The texts of the application come in every language with the same keys: a key missing in
 * one shows its English text there, and one left over is a text nobody reads.
 */
final class MessageCatalogsTest extends TestCase
{
    public function testEveryLanguageHasTheKeysOfTheEnglishCatalog(): void
    {
        $english = self::keys(__DIR__.'/../../translations/messages.en.yaml');
        $files = glob(__DIR__.'/../../translations/messages.*.yaml') ?: [];
        self::assertGreaterThan(1, \count($files));

        foreach ($files as $file) {
            $keys = self::keys($file);
            self::assertSame([], array_values(array_diff($english, $keys)), basename($file).' misses these keys.');
            self::assertSame([], array_values(array_diff($keys, $english)), basename($file).' has keys the English catalog does not.');
        }
    }

    /**
     * The smaller catalogs, and those with no English file (English is in the code): every language has
     * those of Italian, which ErrorCatalogsTest and FieldTypeCatalogsTest hold against the code.
     */
    public function testEveryLanguageHasEveryCatalog(): void
    {
        foreach (self::locales() as $locale) {
            foreach (['email', 'errors', 'field_types', 'GridviewBundle', 'security', 'validators'] as $domain) {
                // Italian words a text of the grid bundle differently: the other languages do not.
                $expected = array_diff(array_keys(self::catalog($domain, 'it')), ['ui_settings.renderer.list']);
                self::assertSame([], array_values(array_diff($expected, array_keys(self::catalog($domain, $locale)))), "$domain.$locale.yaml misses these keys.");
            }
        }
    }

    public function testEveryLanguageKeepsThePlaceholders(): void
    {
        foreach (['messages', 'email'] as $domain) {
            $english = self::catalog($domain, 'en');
            foreach (self::locales() as $locale) {
                foreach (self::catalog($domain, $locale) as $key => $text) {
                    self::assertSame(self::placeholders($english[$key]), self::placeholders($text), "$domain.$locale.yaml: $key");
                }
            }
        }
    }

    /**
     * The calendar of a date filter loads its language from the importmap: without it, it stays in English.
     */
    public function testTheCalendarKnowsEveryLanguage(): void
    {
        $importmap = require __DIR__.'/../../importmap.php';
        self::assertIsArray($importmap);
        foreach (self::locales() as $locale) {
            self::assertArrayHasKey("flatpickr/dist/l10n/$locale.js", $importmap);
        }
    }

    /**
     * @return list<string> the enabled languages but English
     */
    private static function locales(): array
    {
        $config = Yaml::parseFile(__DIR__.'/../../config/packages/translation.yaml');
        self::assertIsArray($config);
        self::assertIsArray($config['framework']);
        self::assertIsArray($config['framework']['enabled_locales']);
        $locales = array_values(array_filter($config['framework']['enabled_locales'], is_string(...)));
        self::assertContains('en', $locales);

        return array_values(array_diff($locales, ['en']));
    }

    /**
     * @return list<string> the placeholders of a text, each once
     */
    private static function placeholders(string $text): array
    {
        preg_match_all('/%[a-z_]+%/', $text, $matches);
        $names = array_values(array_unique($matches[0]));
        sort($names);

        return $names;
    }

    /**
     * @return array<string, string>
     */
    private static function catalog(string $domain, string $locale): array
    {
        $file = __DIR__."/../../translations/$domain.$locale.yaml";
        self::assertFileExists($file);

        $catalog = Yaml::parseFile($file);
        self::assertIsArray($catalog);

        return self::flatten($catalog);
    }

    /**
     * @return list<string> the keys of a catalog, flattened with dots as the translator does
     */
    private static function keys(string $file): array
    {
        $catalog = Yaml::parseFile($file);
        self::assertIsArray($catalog);

        return array_keys(self::flatten($catalog));
    }

    /**
     * @param array<mixed> $messages
     *
     * @return array<string, string>
     */
    private static function flatten(array $messages, string $prefix = ''): array
    {
        $texts = [];
        foreach ($messages as $key => $value) {
            $texts += \is_array($value) ? self::flatten($value, $prefix.$key.'.') : [$prefix.$key => \is_string($value) ? $value : ''];
        }

        return $texts;
    }
}
