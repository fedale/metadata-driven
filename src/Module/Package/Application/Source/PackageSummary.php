<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Source;

/**
 * What a version of a package is and holds, read from its archive without installing it. All of
 * it is its author's text, checked by nobody yet: shown escaped, the README without raw HTML.
 */
final readonly class PackageSummary
{
    /**
     * @param array<string, string>                                                               $requires   the packages it requires: name => constraint
     * @param list<array{name: string, labels: array<string, string>, fields: int, records: int}> $objects    labels: its plural by language, '' for the package's own
     * @param int                                                                                 $records    those of every object, the samples left out
     * @param list<string>                                                                        $forms
     * @param list<string>                                                                        $dashboards
     * @param list<string>                                                                        $workflows
     * @param list<string>                                                                        $roles
     * @param list<string>                                                                        $sections   of the navigation
     * @param list<string>                                                                        $locales    the languages it has texts in
     * @param string|null                                                                         $readme     Markdown
     */
    public function __construct(
        public string $name,
        public string $version,
        public string $label,
        public string $description,
        public string $license,
        public array $requires,
        public array $objects,
        public int $records,
        public int $views,
        public array $forms,
        public array $dashboards,
        public array $workflows,
        public array $roles,
        public array $sections,
        public array $locales,
        public ?string $readme,
        /** The sample records, written only if asked for. */
        public int $samples = 0,
        /** @var list<string> */
        public array $blocks = [],
    ) {
    }

    public function fields(): int
    {
        return array_sum(array_column($this->objects, 'fields'));
    }
}
