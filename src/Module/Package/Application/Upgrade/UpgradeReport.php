<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use App\Shared\Message\Message;

/**
 * What an upgrade did, or, with dryRun, would have done before it was rolled back.
 */
final readonly class UpgradeReport
{
    /**
     * @param list<Message> $applied the changes applied, described
     * @param list<Message> $kept    the conflicts where the instance's version stayed
     */
    public function __construct(
        public string $name,
        public string $from,
        public string $to,
        public bool $dryRun,
        public array $applied,
        public array $kept,
        /** The sample records of the new version, which an upgrade does not load. */
        public int $samples = 0,
    ) {
    }
}
