<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Command;

final readonly class ExportPackageCommand
{
    /**
     * @param list<string>               $objects    the objects exported, with their fields and views
     * @param list<string>               $forms      the forms exported; their objects must be exported too
     * @param array<string, string|null> $seeds      the objects whose records are exported, each with
     *                                               its key field (null: its first unique field)
     * @param list<string>               $workflows  the workflows exported, by name: their current
     *                                               definition (draft, else active)
     * @param list<string>               $roles      the roles exported, by name: every right they give
     *                                               must be on an item exported or of a package required
     * @param list<string>               $sections   the navigation's sections exported, by name: every
     *                                               item must be exported or of a package required
     * @param list<string>               $dashboards the dashboards exported, by name: every object and
     *                                               role they name must be exported or of a package required
     * @param list<string>               $samples    the objects whose records are exported as samples,
     *                                               loaded only if asked for; none of them in $seeds
     * @param list<string>               $blocks     the blocks exported, by name: what they open, place and are
     *                                               seen by must be exported or of a package required
     */
    public function __construct(
        public string $name,
        public string $version,
        public array $objects,
        public array $forms = [],
        public ?string $label = null,
        public ?string $description = null,
        public string $license = 'proprietary',
        public array $seeds = [],
        public array $workflows = [],
        public array $roles = [],
        public array $sections = [],
        public array $dashboards = [],
        public array $samples = [],
        public array $blocks = [],
    ) {
    }
}
