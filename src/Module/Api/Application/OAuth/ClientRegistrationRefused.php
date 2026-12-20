<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use App\Module\Api\Domain\OAuth\RedirectUris;

/**
 * An application's registration refused (RFC 7591, section 3.2.2): its error code and a
 * message safe to send back.
 */
final class ClientRegistrationRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function redirectUris(): self
    {
        return new self('invalid_redirect_uri', \sprintf('redirect_uris: 1 to %d https addresses, or http ones on a loopback host; no fragment.', RedirectUris::MAX));
    }

    public static function metadata(string $message): self
    {
        return new self('invalid_client_metadata', $message);
    }
}
