<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * Client ID Metadata Documents: an application whose client_id is the https URL of a JSON
 * document naming it and its redirect URIs.
 */
interface ClientMetadataSource
{
    /** Whether a client_id is such a document's address. */
    public function isDocumentUrl(string $clientId): bool;

    /**
     * @return array{name: string, redirect_uris: list<string>}|null null: unreadable, or no valid
     *                                                               document for this client_id
     */
    public function read(string $clientId): ?array;
}
