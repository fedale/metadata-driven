<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Uninstall;

/**
 * An object an uninstall deletes, and what the user has in it.
 */
final readonly class UninstalledObject
{
    /**
     * @param int|null     $records   its records; null for an archived object, which nothing reads
     * @param int          $unchanged those the package wrote and nobody changed: the others are the user's
     * @param list<string> $ownFields the fields the user added to it
     */
    public function __construct(
        public string $name,
        public ?int $records,
        public int $unchanged,
        public array $ownFields,
    ) {
    }

    /**
     * The records the user added or changed.
     */
    public function userRecords(): int
    {
        return (int) $this->records - $this->unchanged;
    }
}
