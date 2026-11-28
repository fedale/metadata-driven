<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

/**
 * The browser and the system a session's user agent names, for its row in the account's list
 * ("Firefox on Linux"). A few patterns for the common ones, nothing more: a name it does not know is
 * null, shown as unknown. Names, not translated.
 */
final class DeviceLabel
{
    /** In this order: Edge, Opera and Samsung Internet say Chrome too, and Chrome says Safari. */
    private const array BROWSERS = [
        '~\bEdg(?:e|A|iOS)?/~' => 'Edge',
        '~\b(?:OPR|Opera)/~' => 'Opera',
        '~\bSamsungBrowser/~' => 'Samsung Internet',
        '~\b(?:Firefox|FxiOS)/~' => 'Firefox',
        '~\b(?:Chrome|CriOS|Chromium)/~' => 'Chrome',
        '~\bVersion/[\d.]+.*\bSafari/~' => 'Safari',
    ];

    /** In this order: Android says Linux, and iOS says Mac OS X. */
    private const array SYSTEMS = [
        '~\b(?:iPhone|iPad|iPod)\b~' => 'iOS',
        '~\bAndroid\b~' => 'Android',
        '~\bCrOS\b~' => 'ChromeOS',
        '~\bWindows\b~' => 'Windows',
        '~\bMac OS X\b|\bMacintosh\b~' => 'macOS',
        '~\bLinux\b~' => 'Linux',
    ];

    public static function browser(?string $userAgent): ?string
    {
        return self::match(self::BROWSERS, $userAgent);
    }

    public static function system(?string $userAgent): ?string
    {
        return self::match(self::SYSTEMS, $userAgent);
    }

    /**
     * @param array<string, string> $patterns
     */
    private static function match(array $patterns, ?string $userAgent): ?string
    {
        if (null === $userAgent || '' === $userAgent) {
            return null;
        }
        foreach ($patterns as $pattern => $name) {
            if (1 === preg_match($pattern, $userAgent)) {
                return $name;
            }
        }

        return null;
    }
}
