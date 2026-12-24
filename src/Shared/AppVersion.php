<?php

declare(strict_types=1);

namespace App\Shared;

/**
 * The application's version (docs/releasing.md): the number in the file VERSION, and the commit
 * the image was built from, empty outside an image. In every template as app_version.
 */
final readonly class AppVersion implements \Stringable
{
    public function __construct(
        public string $number,
        public string $commit = '',
    ) {
    }

    public function __toString(): string
    {
        return '' === $this->commit ? $this->number : \sprintf('%s (%s)', $this->number, $this->commit);
    }
}
