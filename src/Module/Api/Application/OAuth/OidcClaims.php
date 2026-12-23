<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use App\Module\Access\Contract\RoleAudience;
use App\Module\Api\Domain\OAuth\OidcScope;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * What an OpenID Connect client learns of whoever signed in (docs/api.md#openid-connect): in the
 * ID token issued with the first access token, and at the user info endpoint, as its scopes
 * allow. Its subject is stable and never their email: a member's user id, a portal user's
 * identity id (both UUIDs, so never the same).
 *
 * A portal user's address is verified once they followed a link mailed to it. A member's is never
 * said to be: an account may be made with a password an admin gave, no link followed, and the
 * accounts keep no trace of which were (a client trusting email_verified would link an account
 * to an address no one proved). A portal user's name is their record's label:
 * the record is the person, and its label is how the workspace names it.
 */
final readonly class OidcClaims
{
    /** How long an ID token is good for: it proves a sign-in, read at once by its client. */
    public const int ID_TOKEN_SECONDS = 300;

    public function __construct(
        private IdTokenSigner $signer,
        private UserManagerInterface $users,
        private PortalIdentitiesInterface $portal,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The subject, and the claims of the scopes, as the user info endpoint answers; null for no
     * one who may still sign in.
     *
     * @param list<string> $scopes
     *
     * @return array<string, mixed>|null
     */
    public function claims(string $identifier, array $scopes): ?array
    {
        $person = $this->person($identifier);

        return null === $person ? null : self::scoped($person, $scopes);
    }

    /**
     * The ID token of a code exchanged for an access token with the openid scope, for its client;
     * null when the person can't be found (one who may no longer sign in is refused the exchange
     * before this, OAuthMembers).
     *
     * @param list<string> $scopes
     */
    public function idToken(string $identifier, string $clientId, array $scopes, string $issuer, ?string $nonce): ?string
    {
        $person = $this->person($identifier);
        if (null === $person) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();

        return $this->signer->sign(array_filter([
            'iss' => $issuer,
            'sub' => $person['sub'],
            'aud' => $clientId,
            'azp' => $clientId,
            'iat' => $now,
            'exp' => $now + self::ID_TOKEN_SECONDS,
            'auth_time' => $person['auth_time'],
            'nonce' => $nonce,
        ], static fn (mixed $value): bool => null !== $value) + self::scoped($person, $scopes));
    }

    /**
     * @param array{sub: string, email: string, email_verified: bool, name: ?string, given_name: ?string, family_name: ?string, auth_time: ?int} $person
     * @param list<string>                                                                                                                       $scopes
     *
     * @return array<string, mixed>
     */
    private static function scoped(array $person, array $scopes): array
    {
        $claims = ['sub' => $person['sub']];
        if (\in_array(OidcScope::Profile->value, $scopes, true)) {
            $claims += array_filter(['name' => $person['name'], 'given_name' => $person['given_name'], 'family_name' => $person['family_name']], static fn (?string $value): bool => null !== $value);
        }
        if (\in_array(OidcScope::Email->value, $scopes, true)) {
            $claims += ['email' => $person['email'], 'email_verified' => $person['email_verified']];
        }

        return $claims;
    }

    /**
     * @return array{sub: string, email: string, email_verified: bool, name: ?string, given_name: ?string, family_name: ?string, auth_time: ?int}|null
     */
    private function person(string $identifier): ?array
    {
        if (RoleAudience::Portal === RoleAudience::of($identifier)) {
            $identity = $this->portal->active($identifier);

            return null === $identity ? null : [
                'sub' => $identity->id,
                'email' => $identity->email,
                'email_verified' => $identity->emailVerified,
                'name' => $this->portal->name($identity),
                'given_name' => null,
                'family_name' => null,
                'auth_time' => $identity->lastLoginAt?->getTimestamp(),
            ];
        }
        try {
            $profile = $this->users->profile($identifier);
        } catch (UserException) {
            return null;
        }
        if (null === $profile->userId) {
            return null;
        }
        $first = self::filled($profile->firstName);
        $last = self::filled($profile->lastName);

        return [
            'sub' => $profile->userId,
            'email' => $profile->email,
            'email_verified' => false,
            'name' => self::filled(trim($first.' '.$last)),
            'given_name' => $first,
            'family_name' => $last,
            // A member's last sign-in isn't in their profile; auth_time is required only when a
            // client asks for max_age, which isn't supported.
            'auth_time' => null,
        ];
    }

    private static function filled(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }
}
