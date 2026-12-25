<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Contract;

use App\Module\Dashboard\Contract\Dto\DashboardSource;
use App\Module\Dashboard\Contract\Exception\InvalidDashboardSource;

/**
 * The dashboards of the current workspace, for the modules that arrange them (the navigation's
 * admin) or carry them (the packages): under the same checks as the admin's own pages. Whether
 * the user may is their caller's to check.
 */
interface WorkspaceDashboardsInterface
{
    /**
     * Every one, whoever sees it.
     *
     * @return array<string, DashboardSource> by id, in the order of their names
     */
    public function all(): array;

    /**
     * Whether the name is one of a page of the app, which no dashboard may have.
     */
    public function isReserved(string $name): bool;

    /**
     * @param array<mixed> $definition
     *
     * @return string its id
     *
     * @throws InvalidDashboardSource a name malformed or taken, a definition the model doesn't allow
     */
    public function create(string $name, array $definition): string;

    /**
     * A new definition, under a new name when it differs: the translations of its texts follow the
     * name, those of the texts it no longer has are removed.
     *
     * @param array<mixed> $definition
     *
     * @throws InvalidDashboardSource
     */
    public function save(string $id, string $name, array $definition): void;

    /**
     * Nothing when there is none.
     */
    public function delete(string $id): void;

    /**
     * How many of the members' own dashboards show one of the objects: a number only, since they
     * are nobody else's to see.
     *
     * @param list<string> $objectNames
     */
    public function countPersonalShowing(array $objectNames): int;
}
