<?php

declare(strict_types=1);

namespace App\Shared\SystemLog;

/**
 * What the system admins' log keeps of a setting's value: the value itself, unless the setting's
 * name says it holds a secret (a password, a token, an API key, a DSN), which is kept as "***". The
 * log is read by every system admin and shipped to other tools: a secret has no business there.
 *
 * The name is a guess, so a value is scrubbed as well: the credentials of a URL
 * (smtp://user:password@host) are masked whatever the setting is called.
 */
final class SecretValue
{
    public const string MASK = '***';

    /**
     * A name holding a secret: the words themselves, and any "…_key" ("totp_key", "secrets.key"),
     * but not "key" alone, the name of the argument naming a setting.
     */
    private const string SECRET_NAME = '/(secret|passw(or)?d|passphrase|pwd|token|credential|auth|cookie|salt|dsn|api[_-]?key|private[_-]?key|[_.-]key$)/i';

    /** A URL's user info: what lies between "scheme://" and "@". */
    private const string URL_USER_INFO = '~(\b[a-z][a-z0-9+.-]*://)[^/\s@]+@~i';

    /**
     * @param string ...$names the setting's names, its namespace and its key: secret when any is
     */
    public static function isSecret(string ...$names): bool
    {
        foreach ($names as $name) {
            if (1 === preg_match(self::SECRET_NAME, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string|list<string> $name the setting's name, or its namespace and its key
     */
    public static function shown(string|array $name, mixed $value): mixed
    {
        if (null === $value) {
            return null;
        }

        return self::isSecret(...(array) $name) ? self::MASK : self::scrubbed($value);
    }

    /** A value with the credentials of the URLs it contains masked. */
    public static function scrubbed(mixed $value): mixed
    {
        if (\is_string($value)) {
            return preg_replace(self::URL_USER_INFO, '$1'.self::MASK.'@', $value) ?? self::MASK;
        }
        if (\is_array($value)) {
            return array_map(self::scrubbed(...), $value);
        }

        return $value;
    }
}
