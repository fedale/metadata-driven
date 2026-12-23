<?php

declare(strict_types=1);

namespace App\Module\Api\Domain;

/**
 * The API keys of the current workspace.
 */
interface ApiKeyStorage
{
    /**
     * @param string $secretHash the SHA-256 of the key's secret, hexadecimal
     */
    public function add(ApiKey $key, string $secretHash): void;

    /**
     * @return list<ApiKey> newest first, the revoked ones included; the personal tokens too
     */
    public function all(): array;

    /**
     * A member's personal tokens.
     *
     * @return list<ApiKey> newest first, the revoked ones included
     */
    public function ofOwner(string $owner): array;

    /**
     * Deletes a member's personal tokens, the revoked ones too.
     *
     * @return int how many
     */
    public function deleteOfOwner(string $owner): int;

    /**
     * Revokes a member's personal tokens that are not revoked already (still listed, on their
     * account page).
     *
     * @return int how many
     */
    public function revokeOfOwner(string $owner, \DateTimeImmutable $at): int;

    /**
     * Revokes the workspace keys $maker made that are not revoked already.
     *
     * @return int how many
     */
    public function revokeMadeBy(string $maker, \DateTimeImmutable $at): int;

    public function find(string $id): ?ApiKey;

    /**
     * The key of this prefix and its secret's hash, null for none in the workspace.
     *
     * @return array{ApiKey, string}|null
     */
    public function findByPrefix(string $prefix): ?array;

    /**
     * @return bool whether the key was found, and not revoked already
     */
    public function revoke(string $id, \DateTimeImmutable $at): bool;

    /**
     * Its last use, at most once a minute: not a write on every request.
     */
    public function touch(string $id, \DateTimeImmutable $at, ?string $ip): void;
}
