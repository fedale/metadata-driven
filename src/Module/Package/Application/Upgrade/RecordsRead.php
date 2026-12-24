<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

/**
 * Records an install or an upgrade looks at, and may tell of when it is refused: those of an
 * object, by some of its fields (names as they are here now).
 */
final readonly class RecordsRead
{
    /**
     * @param list<string> $fields
     * @param string       $where  the document that asks for it
     */
    public function __construct(
        public string $object,
        public array $fields,
        public string $where,
    ) {
    }
}
