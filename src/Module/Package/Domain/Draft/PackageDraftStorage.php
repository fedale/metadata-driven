<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Draft;

/**
 * The drafts of the current workspace (core.package_draft).
 */
interface PackageDraftStorage
{
    /**
     * @return list<PackageDraft> the owner's, by name
     */
    public function owned(string $owner): array;

    public function find(string $owner, string $name): ?PackageDraft;

    /** Inserted, or its files replaced. */
    public function save(PackageDraft $draft): void;

    public function delete(string $owner, string $name): bool;

    /** Every draft of the owner: an account deleted. */
    public function forget(string $owner): void;
}
