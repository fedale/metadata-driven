<?php

declare(strict_types=1);

namespace App\Module\Messaging\Contract\Dto;

use App\Module\Messaging\Contract\ReferenceKind;

/**
 * Something a message names, as its reader may see it: named in their language, for them only.
 */
final readonly class Reference
{
    public function __construct(
        public ReferenceKind $kind,
        public string $id,
        public string $name,
        /** What tells it from another of the same name: a record's object. */
        public ?string $detail = null,
        /** Null when it leads nowhere for this reader. */
        public ?string $url = null,
    ) {
    }

    /** As a message keeps it: never its name. */
    public function token(): string
    {
        return \sprintf('@[%s:%s]', $this->kind->value, $this->id);
    }
}
