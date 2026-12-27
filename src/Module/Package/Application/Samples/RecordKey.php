<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

/**
 * A record, by its object's name and its id.
 *
 * @internal used by SampleRemover
 */
final readonly class RecordKey implements \Stringable
{
    public function __construct(
        public string $object,
        public string $id,
    ) {
    }

    public function __toString(): string
    {
        return $this->object.':'.$this->id;
    }
}
