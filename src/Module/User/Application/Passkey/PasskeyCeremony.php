<?php

declare(strict_types=1);

namespace App\Module\User\Application\Passkey;

use App\Module\User\Domain\Model\User;
use Cose\Algorithms;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * WebAuthn's two exchanges with the browser (web-auth/webauthn-lib): making a passkey and signing
 * in with one. Options go to the browser, its answer comes back and is checked against them.
 * Everything is JSON on the outside.
 *
 * A passkey belongs to the installation's base host (WORKSPACE_BASE_HOST, the "relying party"), so
 * that it works on every workspace's subdomain and on the console. The browsers refuse it on any
 * other host: a workspace's own domain has none (isAvailableOn()).
 *
 * The user is always verified by the device (fingerprint, face, PIN): a passkey is two factors by
 * itself, and its sign-in asks for no code.
 */
final class PasskeyCeremony
{
    private const int TIMEOUT_MILLISECONDS = 300_000;

    private ?SerializerInterface $serializer = null;

    public function __construct(
        #[Autowire(param: 'app.workspace.base_host')]
        private readonly string $baseHost,
        #[Autowire(param: 'app.mail.sender_name')]
        private readonly string $installation,
    ) {
    }

    public function isAvailableOn(string $host): bool
    {
        $rpId = $this->rpId();
        $host = strtolower($host);
        // An IP address is no relying party.
        if ('' === $rpId || false !== filter_var($rpId, \FILTER_VALIDATE_IP)) {
            return false;
        }

        // The browsers take a name of one label (localhost) for a public suffix, as "com": it is a
        // relying party for itself, not for the hosts under it.
        return $host === $rpId || (str_contains($rpId, '.') && str_ends_with($host, '.'.$rpId));
    }

    /**
     * @param list<string> $credentials the account's passkeys, which the device must not hold yet
     */
    public function creationOptions(User $user, array $credentials): string
    {
        return $this->toJson(new PublicKeyCredentialCreationOptions(
            new PublicKeyCredentialRpEntity('' !== $this->installation ? $this->installation : $this->rpId(), $this->rpId()),
            new PublicKeyCredentialUserEntity($user->getEmail(), $user->getId()->toRfc4122(), $user->getDisplayName()),
            random_bytes(32),
            [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            // Kept on the device with the account, so that signing in asks for no email.
            new AuthenticatorSelectionCriteria(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            array_map(fn (string $credential) => $this->credential($credential)->getPublicKeyCredentialDescriptor(), $credentials),
            self::TIMEOUT_MILLISECONDS,
        ));
    }

    /**
     * The same for everyone: it names no account, so it tells nothing of any.
     */
    public function requestOptions(): string
    {
        return $this->toJson(new PublicKeyCredentialRequestOptions(
            random_bytes(32),
            $this->rpId(),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: self::TIMEOUT_MILLISECONDS,
        ));
    }

    /**
     * The passkey just made.
     *
     * @param string $origin the page's own: scheme, host and port
     *
     * @throws PasskeyRefused
     */
    public function checkCreation(string $answer, string $options, string $origin): CheckedCredential
    {
        return $this->check(function () use ($answer, $options, $origin): CredentialRecord {
            $response = $this->answer($answer)->response;
            if (!$response instanceof AuthenticatorAttestationResponse) {
                throw new PasskeyRefused('Not the answer of a creation.');
            }

            return AuthenticatorAttestationResponseValidator::create((new CeremonyStepManagerFactory())->creationCeremony([$origin]))->check(
                $response,
                $this->serializer()->deserialize($options, PublicKeyCredentialCreationOptions::class, 'json'),
                (string) parse_url($origin, \PHP_URL_HOST),
            );
        });
    }

    /**
     * The id of the credential an answer to requestOptions() was made with, not checked yet.
     *
     * @throws PasskeyRefused
     */
    public function credentialId(string $answer): string
    {
        try {
            return self::encodeId($this->answer($answer)->rawId);
        } catch (\Throwable $e) {
            throw PasskeyRefused::because($e);
        }
    }

    /**
     * The credential with its new counter, once its signature is right.
     *
     * @param string $origin the page's own: scheme, host and port
     *
     * @throws PasskeyRefused
     */
    public function checkRequest(string $answer, string $options, string $credential, string $origin): CheckedCredential
    {
        return $this->check(function () use ($answer, $options, $credential, $origin): CredentialRecord {
            $response = $this->answer($answer)->response;
            if (!$response instanceof AuthenticatorAssertionResponse) {
                throw new PasskeyRefused('Not the answer of a sign-in.');
            }

            // No user known beforehand: the answer must name the credential's own.
            return AuthenticatorAssertionResponseValidator::create((new CeremonyStepManagerFactory())->requestCeremony([$origin]))->check(
                $this->credential($credential),
                $response,
                $this->serializer()->deserialize($options, PublicKeyCredentialRequestOptions::class, 'json'),
                (string) parse_url($origin, \PHP_URL_HOST),
                null,
            );
        });
    }

    /**
     * @param \Closure(): CredentialRecord $check
     */
    private function check(\Closure $check): CheckedCredential
    {
        try {
            $record = $check();

            return new CheckedCredential(self::encodeId($record->publicKeyCredentialId), $this->toJson($record));
        } catch (\Throwable $e) {
            // The answer comes from outside: whatever it breaks in the parsers is a refusal.
            throw PasskeyRefused::because($e);
        }
    }

    private function answer(string $answer): PublicKeyCredential
    {
        return $this->serializer()->deserialize($answer, PublicKeyCredential::class, 'json');
    }

    private function credential(string $credential): CredentialRecord
    {
        return $this->serializer()->deserialize($credential, CredentialRecord::class, 'json');
    }

    private function toJson(object $value): string
    {
        // The browsers refuse a null where a member is optional.
        return $this->serializer()->serialize($value, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => \JSON_THROW_ON_ERROR,
        ]);
    }

    private static function encodeId(string $id): string
    {
        return rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    }

    private function rpId(): string
    {
        return strtolower($this->baseHost);
    }

    /**
     * The library's own: the application's serializer does not know its formats.
     */
    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(
            new AttestationStatementSupportManager([new NoneAttestationStatementSupport()]),
        ))->create();
    }
}
