<?php

declare(strict_types=1);

namespace App\Module\User\Application\Passkey;

use App\Module\User\Application\AccountPassword;
use App\Module\User\Domain\Exception\InvalidUser;
use App\Module\User\Domain\Model\Passkey;
use App\Module\User\Domain\Model\User;
use App\Module\User\Domain\Repository\PasskeyRepository;
use App\Module\User\Domain\Repository\UserRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The accounts' passkeys (docs/access.md, "Passkeys"): added from the account page with the
 * password, then each signs in by itself, instead of the password and the second factor.
 */
final class PasskeyManager
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasskeyRepository $passkeys,
        private readonly AccountPassword $password,
        private readonly PasskeyCeremony $ceremony,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<Passkey>
     */
    public function ofAccount(string $email): array
    {
        return $this->passkeys->ofUser($this->user($email)->getId());
    }

    /**
     * What the browser makes a passkey from, once the password is right.
     */
    public function creationOptions(string $email, #[\SensitiveParameter] string $password): string
    {
        $user = $this->password->check($email, $password);

        return $this->ceremony->creationOptions($user, array_map(
            static fn (Passkey $passkey): string => $passkey->credential,
            $this->passkeys->ofUser($user->getId()),
        ));
    }

    /**
     * Adds the passkey the browser made from the options of creationOptions().
     */
    public function add(string $email, string $answer, string $options, string $origin, string $name): void
    {
        $user = $this->user($email);
        $name = self::name($name);
        try {
            $credential = $this->ceremony->checkCreation($answer, $options, $origin);
        } catch (PasskeyRefused $e) {
            $this->logger->warning('A new passkey was refused: {reason}', ['reason' => $e->getMessage(), 'exception' => $e]);

            throw InvalidUser::passkeyRefused();
        }
        if (!$this->passkeys->add(new Passkey(Uuid::v7(), $user->getId(), $credential->id, $credential->json, $name, $this->clock->now()))) {
            throw InvalidUser::passkeyRefused();
        }
    }

    /**
     * The email of the account whose passkey answered the options of a sign-in. Whether it may
     * sign in here is the user provider's to say.
     *
     * @throws PasskeyRefused
     */
    public function authenticate(string $answer, string $options, string $origin): string
    {
        $passkey = $this->passkeys->findByCredentialId($this->ceremony->credentialId($answer)) ?? throw new PasskeyRefused('No such passkey.');
        $checked = $this->ceremony->checkRequest($answer, $options, $passkey->credential, $origin);
        $this->passkeys->recordUse($passkey->id, $checked->json, $this->clock->now());

        return $this->passkeys->ownerEmail($passkey) ?? throw new PasskeyRefused('The account is gone.');
    }

    public function rename(string $email, string $id, string $name): void
    {
        $name = self::name($name);
        if (!Uuid::isValid($id) || !$this->passkeys->rename($this->user($email)->getId(), Uuid::fromString($id), $name)) {
            throw InvalidUser::passkeyNotFound();
        }
    }

    public function remove(string $email, string $id): void
    {
        if (!Uuid::isValid($id) || !$this->passkeys->remove($this->user($email)->getId(), Uuid::fromString($id))) {
            throw InvalidUser::passkeyNotFound();
        }
    }

    private static function name(string $name): string
    {
        $name = trim($name);

        return '' !== $name && mb_strlen($name) <= Passkey::NAME_LENGTH ? $name : throw InvalidUser::passkeyName(Passkey::NAME_LENGTH);
    }

    private function user(string $email): User
    {
        return $this->users->findByEmail(User::normalizeEmail($email)) ?? throw InvalidUser::notFound($email);
    }
}
