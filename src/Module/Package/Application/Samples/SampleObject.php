<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

/**
 * An object, and what removing the samples of a package does to its records.
 */
final readonly class SampleObject
{
    /**
     * @param int $removed the samples that go
     * @param int $changed those that stay, having been changed here
     * @param int $held    those that stay, a record that stays pointing at them
     * @param int $deleted the other records deleted with them
     * @param int $emptied the records that stay and lose a reference to one that goes
     */
    public function __construct(
        public string $name,
        public int $removed = 0,
        public int $changed = 0,
        public int $held = 0,
        public int $deleted = 0,
        public int $emptied = 0,
    ) {
    }
}
