<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\BrandingFile;

/**
 * Where the files of the workspaces' branding are kept, and how they are made from an upload. A
 * deleted workspace's go with it (WorkspaceProvisioner).
 */
interface BrandingFiles
{
    /**
     * Checks an uploaded file, makes it what the kind keeps (a picture resized to WebP, an SVG
     * sanitized) and stores it.
     *
     * @return string the name it is stored under, <hash>.<ext>
     *
     * @throws InvalidBranding too big, of another type, unreadable
     */
    public function store(string $workspaceId, BrandingFile $kind, string $path): string;

    /** The bytes of a stored file; null: none. */
    public function read(string $workspaceId, BrandingFile $kind, string $name): ?string;

    public function delete(string $workspaceId, BrandingFile $kind, string $name): void;
}
