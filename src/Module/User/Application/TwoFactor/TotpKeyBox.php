<?php

declare(strict_types=1);

namespace App\Module\User\Application\TwoFactor;

use App\Module\User\Domain\Exception\InvalidUser;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The TOTP keys of two-factor authentication at rest: encrypted with SECURITY_TOTP_KEY (32 random
 * bytes in base64, user:2fa:key prints one), sodium's secretbox, a nonce per key. Without the key,
 * 2FA cannot be turned on; with another key, the keys stored before cannot be read (the accounts
 * then need user:2fa:disable).
 */
final class TotpKeyBox
{
    public function __construct(
        #[Autowire(param: 'app.security.totp_key')]
        #[\SensitiveParameter]
        private readonly string $key,
    ) {
    }

    public static function newKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    public function isConfigured(): bool
    {
        return null !== $this->rawKey();
    }

    public function encrypt(#[\SensitiveParameter] string $secret): string
    {
        $key = $this->rawKey() ?? throw InvalidUser::twoFactorUnavailable();
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, $key));
    }

    /**
     * @return string|null null when it cannot be read: no key, another key, not a box
     */
    public function decrypt(string $box): ?string
    {
        $key = $this->rawKey();
        $bytes = base64_decode($box, true);
        if (null === $key || false === $bytes || \strlen($bytes) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $secret = sodium_crypto_secretbox_open(substr($bytes, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($bytes, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);

        return false === $secret ? null : $secret;
    }

    private function rawKey(): ?string
    {
        $key = base64_decode($this->key, true);

        return false !== $key && \SODIUM_CRYPTO_SECRETBOX_KEYBYTES === \strlen($key) ? $key : null;
    }
}
