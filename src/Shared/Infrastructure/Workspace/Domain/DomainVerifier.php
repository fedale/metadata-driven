<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Domain;

/**
 * Whether a domain publishes a TXT record: the proof that whoever controls its DNS asked for it to
 * be a workspace's. Behind a port so that the tests resolve nothing.
 */
interface DomainVerifier
{
    /**
     * @param string $name  the record's name, e.g. _md-verify.crm.acme.com
     * @param string $value the token it must hold, among its TXT strings
     */
    public function hasTxtRecord(string $name, string $value): bool;
}
