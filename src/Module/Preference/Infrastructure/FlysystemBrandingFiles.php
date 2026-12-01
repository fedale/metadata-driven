<?php

declare(strict_types=1);

namespace App\Module\Preference\Infrastructure;

use App\Module\Preference\Application\Branding\BrandingFiles;
use App\Module\Preference\Application\Branding\InvalidBranding;
use App\Module\Preference\Contract\BrandingFile;
use enshrined\svgSanitize\Sanitizer;
use Imagine\Exception\RuntimeException as ImagineException;
use Imagine\Filter\Basic\Autorotate;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\ManipulatorInterface;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The files of the branding in the workspace_branding storage (flysystem.yaml):
 * `<workspace id>/<kind>-<hash>.<ext>`, the hash of the bytes kept.
 *
 * - The pictures of the sign-in page (JPEG, PNG, WebP) are turned upright, made narrower when they
 *   are wider than their kind needs, and kept as WebP.
 * - The logo (SVG, PNG) and the favicon (ICO, PNG, SVG) are kept as they are, an SVG once
 *   sanitized: no scripts, no event handlers, no references outside it. They are served to anyone
 *   (the sign-in page shows them), with a policy that runs nothing besides (BrandingController).
 */
final class FlysystemBrandingFiles implements BrandingFiles
{
    // GD decodes the whole bitmap, about 4 bytes a pixel: 40 megapixels is some 160 MB.
    private const int MAX_PIXELS = 40_000_000;

    private const array PICTURE_TYPES = [\IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_WEBP];

    /** The types an SVG may be detected as: with no XML declaration it is plain text to finfo. */
    private const array SVG_MIMES = ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/plain', 'text/html'];

    private const array ICO_MIMES = ['image/vnd.microsoft.icon', 'image/x-icon', 'image/ico'];

    public function __construct(
        #[Target('workspace_branding.storage')]
        private readonly FilesystemOperator $storage,
    ) {
    }

    public function store(string $workspaceId, BrandingFile $kind, string $path): string
    {
        $size = @filesize($path);
        if (false === $size) {
            throw InvalidBranding::unreadable();
        }
        if ($size > $kind->maxBytes()) {
            throw InvalidBranding::tooBig($kind);
        }
        $mime = (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($path);

        [$bytes, $extension] = match ($kind) {
            BrandingFile::Foreground => $this->picture($path, 1200),
            BrandingFile::Background => $this->picture($path, 1920),
            BrandingFile::Logo => match (true) {
                'image/png' === $mime => [$this->png($path), 'png'],
                \in_array($mime, self::SVG_MIMES, true) => [$this->svg($path), 'svg'],
                default => throw InvalidBranding::wrongType($kind),
            },
            BrandingFile::Favicon => match (true) {
                'image/png' === $mime => [$this->png($path), 'png'],
                \in_array($mime, self::ICO_MIMES, true) => [$this->ico($path), 'ico'],
                \in_array($mime, self::SVG_MIMES, true) => [$this->svg($path), 'svg'],
                default => throw InvalidBranding::wrongType($kind),
            },
        };
        if (null === $bytes) {
            throw InvalidBranding::wrongType($kind);
        }

        $name = substr(hash('sha256', $bytes), 0, 16).'.'.$extension;
        $this->storage->write(self::key($workspaceId, $kind, $name), $bytes);

        return $name;
    }

    public function read(string $workspaceId, BrandingFile $kind, string $name): ?string
    {
        try {
            return $this->storage->read(self::key($workspaceId, $kind, $name));
        } catch (FilesystemException) {
            return null;
        }
    }

    public function delete(string $workspaceId, BrandingFile $kind, string $name): void
    {
        $this->storage->delete(self::key($workspaceId, $kind, $name));
    }

    /**
     * A picture, upright, at most this wide, as WebP.
     *
     * @return array{string, string}
     */
    private function picture(string $path, int $maxWidth): array
    {
        $info = @getimagesize($path);
        if (false === $info || !\in_array($info[2], self::PICTURE_TYPES, true)) {
            throw InvalidBranding::wrongType(BrandingFile::Background);
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw InvalidBranding::unreadable();
        }
        try {
            $image = (new Autorotate())->apply((new Imagine())->open($path));
            $box = $image->getSize();
            if ($box->getWidth() > $maxWidth) {
                $image = $image->thumbnail(new Box($maxWidth, (int) ceil($box->getHeight() * $maxWidth / $box->getWidth())), ManipulatorInterface::THUMBNAIL_INSET);
            }

            return [$image->get('webp', ['webp_quality' => 82]), 'webp'];
        } catch (ImagineException) {
            // Its header said image, yet GD cannot decode it (a truncated file).
            throw InvalidBranding::unreadable();
        }
    }

    private function png(string $path): ?string
    {
        $info = @getimagesize($path);

        return false !== $info && \IMAGETYPE_PNG === $info[2] && $info[0] * $info[1] <= self::MAX_PIXELS ? (string) file_get_contents($path) : null;
    }

    private function ico(string $path): ?string
    {
        $info = @getimagesize($path);

        return false !== $info && \IMAGETYPE_ICO === $info[2] ? (string) file_get_contents($path) : null;
    }

    /** An SVG, sanitized; null: none, or nothing left of it. */
    private function svg(string $path): ?string
    {
        $markup = (string) file_get_contents($path);
        if (!str_contains($markup, '<svg')) {
            return null;
        }
        $sanitizer = new Sanitizer();
        $sanitizer->removeRemoteReferences(true);
        $clean = $sanitizer->sanitize($markup);

        return \is_string($clean) && str_contains($clean, '<svg') ? $clean : null;
    }

    private static function key(string $workspaceId, BrandingFile $kind, string $name): string
    {
        return \sprintf('%s/%s-%s', strtolower($workspaceId), $kind->value, $name);
    }
}
