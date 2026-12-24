<?php

declare(strict_types=1);

namespace App\Module\User\Application\Passkey;

/**
 * The browser's answer does not check: why is for the logs, never for the page.
 */
final class PasskeyRefused extends \RuntimeException
{
    public static function because(\Throwable $e): self
    {
        return $e instanceof self ? $e : new self($e->getMessage(), previous: $e);
    }
}
