<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Draft;

use App\Module\Package\Domain\Draft\PackageDraft;
use App\Shared\Message\Message;

/**
 * An installed package written back as a draft (InstalledPackageDrafts).
 */
final readonly class ExportedDraft
{
    /**
     * @param list<Message> $changedHere what this workspace changed since the version installed:
     *                                   in the draft, as it is now
     * @param list<string>  $leftOut     the fields and views added here to its objects
     *                                   (deal.priority): the workspace's, not in the draft
     */
    public function __construct(
        public PackageDraft $draft,
        public string $version,
        public array $changedHere,
        public array $leftOut,
    ) {
    }
}
