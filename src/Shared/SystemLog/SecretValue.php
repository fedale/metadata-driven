<?php

declare(strict_types=1);

namespace App\Shared\SystemLog;

/**
 * What the system admins' log keeps of a setting's value: the value itself, unless the setting's
 * name says it holds a secret (a password, a token, an API key), which is kept as "***". The log
 * is read by every system admin and shipped to other tools: a secret has no business there.
 */
final class SecretValue
{
    public const string MASK = '***';

    private const string SECRET_NAME = '/(secret|passw(or)?d|token|api[_-]?key|private[_-]?key|credential)/i';

    public static function isSecret(string $name): bool
    {
        return 1 === preg_match(self::SECRET_NAME, $name);
    }

    public static function shown(string $name, mixed $value): mixed
    {
        return null !== $value && self::isSecret($name) ? self::MASK : $value;
    }
}
