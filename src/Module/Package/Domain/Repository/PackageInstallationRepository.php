<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Repository;

use App\Module\Package\Domain\Model\PackageInstallation;

interface PackageInstallationRepository
{
    public function findByName(string $name): ?PackageInstallation;

    /**
     * The same, as it is in the database now, no one else changing it until the transaction ends:
     * two operations on it wait for each other.
     */
    public function lockByName(string $name): ?PackageInstallation;

    /**
     * @return list<PackageInstallation> by name
     */
    public function all(): array;

    public function save(PackageInstallation $installation): void;

    public function remove(PackageInstallation $installation): void;
}
