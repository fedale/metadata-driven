<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Source;

use App\Module\Package\Domain\Model\PackageInstallation;

/**
 * A package an index offers, with what it would do here: install, upgrade the version installed,
 * or nothing.
 */
final readonly class PackageOffer
{
    public const string INSTALL = 'install';
    public const string UPGRADE = 'upgrade';

    /**
     * @param string|null $action    self::INSTALL, self::UPGRADE, or null for nothing to do
     * @param string|null $installed the version installed here
     */
    private function __construct(
        public LocatedPackage $located,
        public ?string $action,
        public ?string $installed,
    ) {
    }

    public static function of(LocatedPackage $located, ?PackageInstallation $here): self
    {
        return new self($located, match (true) {
            null === $here => self::INSTALL,
            version_compare($here->getVersion(), $located->entry->version, '<') => self::UPGRADE,
            default => null,
        }, $here?->getVersion());
    }
}
