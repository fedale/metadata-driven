<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Source;

/**
 * What the packages of an index are about: a category each, and tags, from the search.json the
 * catalog publishes beside its index.json. It is not signed, and serves to browse only: nothing
 * is installed on its word. An index without one has its packages unclassified.
 */
final readonly class PackageCategories
{
    private const string NAME = '~^[a-z0-9][a-z0-9-]{0,49}$~';
    private const int MAX_LABEL = 100;
    private const int MAX_TAGS = 20;

    /**
     * @param array<string, string>                                           $labels   category => label, in the order to show them
     * @param array<string, array{category: string|null, tags: list<string>}> $packages by package name
     */
    private function __construct(
        public array $labels = [],
        private array $packages = [],
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * Whatever is not as expected is left out: a mistake there must not hide the packages.
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!\is_array($data)) {
            return self::none();
        }
        $labels = [];
        foreach (\is_array($data['categories'] ?? null) ? $data['categories'] : [] as $name => $label) {
            if (self::isName($name) && \is_string($label) && '' !== trim($label)) {
                $labels[$name] = mb_substr(trim($label), 0, self::MAX_LABEL);
            }
        }
        $packages = [];
        foreach (\is_array($data['packages'] ?? null) ? $data['packages'] : [] as $package) {
            if (!\is_array($package) || !\is_string($package['name'] ?? null)) {
                continue;
            }
            $category = $package['category'] ?? null;
            $tags = \is_array($package['tags'] ?? null) ? array_filter($package['tags'], self::isName(...)) : [];
            $packages[$package['name']] = [
                'category' => \is_string($category) && isset($labels[$category]) ? $category : null,
                'tags' => \array_slice(array_values(array_unique($tags)), 0, self::MAX_TAGS),
            ];
        }

        return new self($labels, $packages);
    }

    public function categoryOf(string $package): ?string
    {
        return $this->packages[$package]['category'] ?? null;
    }

    /**
     * @return list<string>
     */
    public function tagsOf(string $package): array
    {
        return $this->packages[$package]['tags'] ?? [];
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private static function isName(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match(self::NAME, $value);
    }
}
