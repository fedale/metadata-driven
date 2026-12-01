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
    /** The language the user reads the application in, or "auto" (the browser's); null: inherited. */
    private ?string $locale = null;
    /** Whether the notifications come by email too, not only to the bell. */
    private bool $notifyByEmail = false;
    /** The colour theme, light, dark or "auto" (the device's); null: inherited. */
    private ?string $theme = null;

    /**
     * The formats of dates, times and numbers (docs/settings.md), each a value of its preference or
     * "auto"; null: inherited from the workspace or the system.
     */
    private ?string $timezone = null;
    private ?string $dateFormat = null;
    private ?string $timeFormat = null;
    private ?string $numberFormat = null;
    private ?string $weekStart = null;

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

    /**
     * @param array<string, string|null> $formats Profile::FORMATS => a value, null to inherit; the
     *                                            formats not passed are left as they are
     */
    public function changeFormats(array $formats): void
    {
        foreach ($formats as $format => $value) {
            match ($format) {
                'timezone' => $this->timezone = $value,
                'date_format' => $this->dateFormat = $value,
                'time_format' => $this->timeFormat = $value,
                'number_format' => $this->numberFormat = $value,
                'week_start' => $this->weekStart = $value,
                default => throw new \InvalidArgumentException(\sprintf('No format "%s" in a profile.', $format)),
            };
        }
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @return array{timezone: ?string, date_format: ?string, time_format: ?string, number_format: ?string, week_start: ?string}
     */
    public function getFormats(): array
    {
        return [
            'timezone' => $this->timezone,
            'date_format' => $this->dateFormat,
            'time_format' => $this->timeFormat,
            'number_format' => $this->numberFormat,
            'week_start' => $this->weekStart,
        ];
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
