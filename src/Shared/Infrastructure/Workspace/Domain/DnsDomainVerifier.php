<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Domain;

/**
 * Asks the system's resolver, with PHP's dns_get_record(). A lookup that fails (no record, no
 * network) is no proof: false.
 */
final class DnsDomainVerifier implements DomainVerifier
{
    public function hasTxtRecord(string $name, string $value): bool
    {
        // dns_get_record() warns on a failed lookup, which is an answer here, not an error.
        set_error_handler(static fn (): bool => true);
        try {
            $records = dns_get_record($name, \DNS_TXT);
        } finally {
            restore_error_handler();
        }
        if (!\is_array($records)) {
            return false;
        }
        foreach ($records as $record) {
            $texts = \is_array($record['entries'] ?? null) ? $record['entries'] : [$record['txt'] ?? null];
            if (\in_array($value, $texts, true) || ($record['txt'] ?? null) === $value) {
                return true;
            }
        }

        return false;
    }
}
