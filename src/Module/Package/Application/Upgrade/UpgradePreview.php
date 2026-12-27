<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use App\Shared\Message\Message;

/**
 * What an upgrade would do, computed without changing anything: the changes it would apply,
 * the conflicts to resolve first, and what refuses it outright.
 */
final readonly class UpgradePreview
{
    /**
     * Each change and refusal is a Message to read in the user's language, or a plain string: a
     * problem the package format's checks found, which is English only.
     *
     * @param list<string|Message> $changes   the changes no one disputes, and the conflicts given to the new version
     * @param list<ConflictView>   $conflicts
     * @param list<string|Message> $refusals  nothing can be upgraded while there is one
     * @param list<RecordsRead>    $reads     the records trying it looks at, besides its seeds'
     * @param list<RecordsWritten> $writes    the records it writes, of the objects already here
     * @param list<Change>         $planned   the changes it makes to the package's items
     */
    public function __construct(
        public string $name,
        public string $from,
        public string $to,
        public array $changes,
        public array $conflicts,
        public array $refusals,
        public array $reads = [],
        public array $writes = [],
        public array $planned = [],
        /** The sample records of the new version, which an upgrade does not load. */
        public int $samples = 0,
    ) {
    }
}
