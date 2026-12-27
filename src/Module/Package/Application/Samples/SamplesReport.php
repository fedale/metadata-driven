<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

/**
 * What removing the samples of a package takes away, or has taken away, and what stays. Numbers
 * only: whoever administers the packages may not be allowed to read the records.
 */
final readonly class SamplesReport
{
    /**
     * @param bool               $all         whether those changed here go too
     * @param list<SampleObject> $objects     those with a record that goes, stays or loses a reference
     * @param int                $archived    the samples of objects archived here, which stay
     * @param string             $fingerprint of the records it is about: the same one means that what the
     *                                        user confirmed is still what would happen
     */
    public function __construct(
        public string $name,
        public string $version,
        public bool $all,
        public array $objects,
        public int $archived,
        public string $fingerprint,
    ) {
    }

    public function removed(): int
    {
        return array_sum(array_map(static fn (SampleObject $object): int => $object->removed, $this->objects));
    }

    /**
     * The samples that stay, those of the archived objects included.
     */
    public function kept(): int
    {
        return $this->archived + array_sum(array_map(static fn (SampleObject $object): int => $object->changed + $object->held, $this->objects));
    }

    /**
     * The records that are no samples of the package and are deleted with them.
     */
    public function deleted(): int
    {
        return array_sum(array_map(static fn (SampleObject $object): int => $object->deleted, $this->objects));
    }

    public function emptied(): int
    {
        return array_sum(array_map(static fn (SampleObject $object): int => $object->emptied, $this->objects));
    }
}
