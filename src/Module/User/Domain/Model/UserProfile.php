<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Model;

use Symfony\Component\Uid\Uuid;

/**
 * The person behind a user, one-to-one with User: kept apart from the login identity.
 */
class UserProfile
{
    private ?string $firstName;
    private ?string $lastName;
    /** The language the user reads the application in; null: the browser's. */
    private ?string $locale = null;
    /** Whether the notifications come by email too, not only to the bell. */
    private bool $notifyByEmail = false;
    /** The colour theme, light or dark; null: the system's. */
    private ?string $theme = null;

    /** The version of the photo (AccountPhotos), which its URL names; null: the initials. */
    private ?string $photo = null;
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        private Uuid $id,
        private User $user,
        ?string $firstName = null,
        ?string $lastName = null,
    ) {
        $this->rename($firstName, $lastName);
        $user->attachProfile($this);
    }

    public function rename(?string $firstName, ?string $lastName): void
    {
        $this->firstName = self::clean($firstName);
        $this->lastName = self::clean($lastName);
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function changeLocale(?string $locale): void
    {
        $this->locale = $locale;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function changeTheme(?string $theme): void
    {
        $this->theme = $theme;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getTheme(): ?string
    {
        return $this->theme;
    }

    public function changePhoto(?string $version): void
    {
        $this->photo = $version;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getPhoto(): ?string
    {
        return $this->photo;
    }

    public function chooseNotificationsByEmail(bool $byEmail): void
    {
        $this->notifyByEmail = $byEmail;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function notifiesByEmail(): bool
    {
        return $this->notifyByEmail;
    }

    public function getFullName(): string
    {
        return trim(($this->firstName ?? '').' '.($this->lastName ?? ''));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private static function clean(?string $value): ?string
    {
        $value = null !== $value ? trim($value) : null;

        return '' === $value ? null : $value;
    }
}
