<?php

declare(strict_types=1);

namespace App\Module\User\Application\Photo;

use App\Module\User\Contract\Exception\UserException;

/**
 * The profile photos: kept apart from the workspaces' files, the accounts being global, as WebP
 * squares of each PhotoSize. A version names one photo of an account: a new photo is a new
 * version, so its URL changes and may be cached for good.
 */
interface AccountPhotos
{
    /**
     * Crops the image to a centred square and keeps it in every size; the original is not kept.
     *
     * @return string the photo's version
     *
     * @throws UserException not an image GD can read, or too large to decode
     */
    public function store(string $userId, string $path): string;

    /**
     * @return string|null the WebP bytes, null for no such photo
     */
    public function read(string $userId, string $version, PhotoSize $size): ?string;

    /**
     * Deletes every size of one version; nothing when it is gone already.
     */
    public function delete(string $userId, string $version): void;
}
