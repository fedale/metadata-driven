<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * How an application came to be known.
 */
enum OAuthClientKind: string
{
    /** By an admin of the workspace, on the API keys page. */
    case Registered = 'registered';
    /** By itself, at /oauth/register (RFC 7591): unverified, as its consent page says. */
    case Dynamic = 'dynamic';
    /** By the URL of its metadata document, its client_id (Client ID Metadata Documents). */
    case Metadata = 'metadata';
}
