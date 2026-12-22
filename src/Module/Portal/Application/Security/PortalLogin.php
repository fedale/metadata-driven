<?php

declare(strict_types=1);

namespace App\Module\Portal\Application\Security;

/**
 * The identifier a portal's sign-in hands the security layer: "<object>/<value typed>". The
 * object is part of it, so that the provider looks the value up in that portal only, and so that
 * the login throttling counts the tries per portal and value. Object names have no slash
 * ([a-z][a-z0-9_]*): the first one splits.
 */
final class PortalLogin
{
    private const string SEPARATOR = '/';

    public static function identifier(string $object, string $value): string
    {
        return $object.self::SEPARATOR.trim($value);
    }

    /**
     * @return array{string, string}|null the object and the value, or null for no such identifier
     */
    public static function parse(string $identifier): ?array
    {
        $parts = explode(self::SEPARATOR, $identifier, 2);

        return 2 === \count($parts) && '' !== $parts[0] && '' !== $parts[1] ? [$parts[0], $parts[1]] : null;
    }
}
