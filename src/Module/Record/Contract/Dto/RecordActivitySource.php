<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * Through what the record writes of an operation are made, for their activity
 * (RecordActivityScopeInterface): a workflow's run, an import, a package, a command.
 */
final readonly class RecordActivitySource
{
    /**
     * @param string|null $ref   what the path names: the run's id, the import's job, the package's name...
     * @param string|null $label its name, as it is now: the workflow's, the file's, the package and its version
     * @param string|null $actor the email of whoever the writes are for, when no one is signed in
     *                           (a run in the worker, for whoever triggered it); null: the one signed
     *                           in, or the outer source's
     */
    public function __construct(
        public RecordActivityPath $path,
        public ?string $ref = null,
        public ?string $label = null,
        public ?string $actor = null,
    ) {
    }
}
