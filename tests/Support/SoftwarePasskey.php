<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A device holding one passkey, as a browser answers with it: a real ES256 key, so that what the
 * application checks (challenge, origin, relying party, flags, signature, counter) is checked.
 */
final class SoftwarePasskey
{
    private const int USER_PRESENT = 0x01;
    private const int USER_VERIFIED = 0x04;
    private const int HAS_CREDENTIAL = 0x40;

    public bool $verifiesUser = true;
    public string $origin;
    public int $counter = 0;

    private readonly \OpenSSLAsymmetricKey $key;
    private readonly string $id;
    private string $userHandle = '';

    public function __construct(string $origin = 'http://localhost')
    {
        $this->origin = $origin;
        $this->id = random_bytes(16);
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->key = false !== $key ? $key : throw new \RuntimeException('No EC key.');
    }

    /**
     * @param array<mixed> $options the options of the creation
     */
    public function create(array $options): string
    {
        \assert(\is_array($options['rp']) && \is_array($options['user']) && \is_string($options['user']['id']));
        $this->userHandle = $options['user']['id'];
        $details = openssl_pkey_get_details($this->key);
        \assert(\is_array($details) && \is_array($details['ec']) && \is_string($details['ec']['x']) && \is_string($details['ec']['y']));
        // The COSE key, in CBOR: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}.
        $coseKey = "\xA5\x01\x02\x03\x26\x20\x01"
            ."\x21\x58\x20".str_pad($details['ec']['x'], 32, "\0", \STR_PAD_LEFT)
            ."\x22\x58\x20".str_pad($details['ec']['y'], 32, "\0", \STR_PAD_LEFT);
        $data = $this->authenticatorData($options['rp']['id'], self::HAS_CREDENTIAL)
            .str_repeat("\0", 16).pack('n', \strlen($this->id)).$this->id.$coseKey;
        // {"fmt": "none", "attStmt": {}, "authData": data}
        $attestation = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".\chr(\strlen($data)).$data;

        return $this->answer([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => self::encode($attestation),
            'transports' => ['internal'],
        ]);
    }

    /**
     * @param array<mixed> $options the options of the sign-in
     */
    public function sign(array $options): string
    {
        ++$this->counter;
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $data = $this->authenticatorData($options['rpId'], 0);
        openssl_sign($data.hash('sha256', $clientData, true), $signature, $this->key, \OPENSSL_ALGO_SHA256);
        \assert(\is_string($signature));

        return $this->answer([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($data),
            'signature' => self::encode($signature),
            'userHandle' => $this->userHandle,
        ]);
    }

    private function authenticatorData(mixed $rpId, int $flags): string
    {
        \assert(\is_string($rpId));

        return hash('sha256', $rpId, true)
            .\chr(self::USER_PRESENT | ($this->verifiesUser ? self::USER_VERIFIED : 0) | $flags)
            .pack('N', $this->counter);
    }

    private function clientData(string $type, mixed $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $response
     */
    private function answer(array $response): string
    {
        $id = self::encode($this->id);

        return json_encode(['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response, 'clientExtensionResults' => new \stdClass()], \JSON_THROW_ON_ERROR);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
