<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Infrastructure\Workspace\Domain\DomainVerifier;

/**
 * The tests' DNS: the TXT records they publish, nothing else. Wired in place of DnsDomainVerifier
 * (config/services.yaml, when@test).
 */
final class FakeDomainVerifier implements DomainVerifier
{
    /** @var array<string, list<string>> */
    private array $records = [];

    public function publish(string $name, string $value): void
    {
        $this->records[$name][] = $value;
    }

    public function withdraw(string $name): void
    {
        unset($this->records[$name]);
    }

    public function hasTxtRecord(string $name, string $value): bool
    {
        return \in_array($value, $this->records[$name] ?? [], true);
    }
}
