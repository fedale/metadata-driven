<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * A card another module shows on a record's page: its title, and the address of what it holds,
 * loaded lazily in a Turbo frame named "record-panel-<id>" (the page at $url answers with that
 * frame; without JavaScript, the link opens it).
 */
final readonly class RecordPanel
{
    public function __construct(
        /** Unique on the page: lowercase letters, digits, dashes. */
        public string $id,
        /** Translated. */
        public string $title,
        public string $url,
    ) {
        if (1 !== preg_match('/^[a-z0-9-]+$/', $id)) {
            throw new \InvalidArgumentException(\sprintf('A record panel\'s id is lowercase letters, digits and dashes: "%s" is not.', $id));
        }
    }

    /** The id of its Turbo frame. */
    public function frameId(): string
    {
        return 'record-panel-'.$this->id;
    }
}
