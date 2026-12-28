<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Shared\Message\Message;

/**
 * What an install did, or, with dryRun, would have done before it was rolled back.
 */
final readonly class InstallReport
{
    /**
     * @param list<string>         $objects        the objects created
     * @param list<string>         $forms          the forms saved
     * @param list<string>         $skippedLocales languages of the package this instance does not have
     * @param list<string>         $workflows      the workflows created, as drafts
     * @param list<string>         $roles          the roles created, assigned to no one
     * @param list<string>         $sections       the navigation sections created
     * @param list<string>         $dashboards     the dashboards created
     * @param list<string|Message> $samplesRefused why the samples cannot be loaded, found by a trial: the
     *                                             package itself can be installed
     * @param list<string>         $blocks         the blocks created, placed nowhere
     */
    public function __construct(
        public string $name,
        public string $version,
        /** Where it came from: its directory, or the address of its index. */
        public string $source,
        public bool $dryRun,
        public array $objects,
        public int $fields,
        public int $views,
        public array $forms,
        public int $translations,
        public int $records,
        public array $skippedLocales,
        public array $workflows = [],
        public array $roles = [],
        public array $sections = [],
        public array $dashboards = [],
        /** The sample records the package has. */
        public int $samples = 0,
        /** Whether they were loaded, being asked for. */
        public bool $samplesLoaded = false,
        public array $samplesRefused = [],
        public array $blocks = [],
    ) {
    }
}
