<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Photo;

use App\Module\User\Application\Photo\AccountPhotos;
use App\Module\User\Application\Photo\PhotoSize;
use App\Module\User\Domain\Exception\InvalidUser;
use Imagine\Exception\RuntimeException as ImagineException;
use Imagine\Filter\Basic\Autorotate;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\ManipulatorInterface;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The profile photos in the account_photos storage (flysystem.yaml), made with GD:
 * `<user id>/<version>-<size>.webp`, a centred square of each PhotoSize, turned upright first (a
 * phone's JPEG says how in its EXIF data).
 */
final class FlysystemAccountPhotos implements AccountPhotos
{
    /** The kinds of image read; the form refuses the others first. */
    private const array TYPES = [\IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_WEBP];

    // GD decodes the whole bitmap, about 4 bytes a pixel: 40 megapixels is some 160 MB. A larger
    // image (or a small file that decompresses to a huge one) is refused before it is decoded.
    private const int MAX_PIXELS = 40_000_000;

    public function __construct(
        #[Target('account_photos.storage')]
        private readonly FilesystemOperator $storage,
    ) {
    }

    public function store(string $userId, string $path): string
    {
        $info = @getimagesize($path);
        if (false === $info || !\in_array($info[2], self::TYPES, true) || $info[0] * $info[1] > self::MAX_PIXELS || $info[0] < 1 || $info[1] < 1) {
            throw InvalidUser::unreadablePhoto();
        }

        $version = bin2hex(random_bytes(8));
        try {
            $image = (new Autorotate())->apply((new Imagine())->open($path));
            foreach (PhotoSize::cases() as $size) {
                $bytes = $image->thumbnail(new Box($size->pixels(), $size->pixels()), ManipulatorInterface::THUMBNAIL_OUTBOUND)
                    ->get('webp', ['webp_quality' => 85]);
                $this->storage->write(self::key($userId, $version, $size), $bytes);
            }
        } catch (ImagineException) {
            // Its header said image, yet GD cannot decode it (a truncated file).
            $this->delete($userId, $version);

            throw InvalidUser::unreadablePhoto();
        }

        return $version;
    }

    public function read(string $userId, string $version, PhotoSize $size): ?string
    {
        try {
            return $this->storage->read(self::key($userId, $version, $size));
        } catch (FilesystemException) {
            return null;
        }
    }

    public function delete(string $userId, string $version): void
    {
        foreach (PhotoSize::cases() as $size) {
            $this->storage->delete(self::key($userId, $version, $size));
        }
    }

    private static function key(string $userId, string $version, PhotoSize $size): string
    {
        return \sprintf('%s/%s-%s.webp', strtolower($userId), $version, $size->value);
    }
}
