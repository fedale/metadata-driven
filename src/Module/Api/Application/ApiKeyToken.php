<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\Api\Domain\ApiKey;

/**
 * An API key's token, as a client sends it: md_<prefix>_<secret>, mdp_<prefix>_<secret> for a
 * personal token. The prefix (12 hexadecimal characters) finds the key; the secret (32 random
 * bytes, base64url) is checked against its hash. The "md_" or "mdp_" in front lets a secret
 * scanner tell the token apart, and must be the key's kind.
 */
final readonly class ApiKeyToken
{
    private const string PATTERN = '/^(md|mdp)_([0-9a-f]{12})_([A-Za-z0-9_-]{43})$/';

    private function __construct(
        public string $prefix,
        public string $secret,
        public bool $personal = false,
    ) {
    }

    public static function generate(bool $personal = false): self
    {
        return new self(bin2hex(random_bytes(6)), rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), $personal);
    }

    /**
     * Null for a string that is no token's.
     */
    public static function parse(string $token): ?self
    {
        return 1 === preg_match(self::PATTERN, $token, $match) ? new self($match[2], $match[3], ApiKey::PERSONAL_MARK === $match[1]) : null;
    }

    public function hash(): string
    {
        return hash('sha256', $this->secret);
    }

    public function matches(string $hash): bool
    {
        return hash_equals($hash, $this->hash());
    }

    public function __toString(): string
    {
        return \sprintf('%s_%s_%s', $this->personal ? ApiKey::PERSONAL_MARK : ApiKey::KEY_MARK, $this->prefix, $this->secret);
    }
}
