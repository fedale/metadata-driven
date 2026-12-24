<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A field as a dashboard names it: one of the object's own ("stage"), or one of the record a
 * relation of it points at ("customer.city").
 */
final readonly class FieldPath
{
    /** @param string|null $via the relation; null for a field of the object itself */
    public function __construct(
        public string $field,
        public ?string $via = null,
    ) {
    }

    public static function parse(string $path): self
    {
        $parts = explode('.', $path, 2);

        return isset($parts[1]) ? new self($parts[1], $parts[0]) : new self($path);
    }
}
