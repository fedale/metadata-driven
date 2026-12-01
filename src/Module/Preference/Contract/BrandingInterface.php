<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

use App\Module\Preference\Contract\Dto\Branding;

/**
 * The branding of the request's workspace (docs/settings.md, "Branding"). A workspace's only: the
 * console and the system have none, nor does a workspace inherit any.
 */
interface BrandingInterface
{
    /** The fedale/setting-bundle namespace of the branding. */
    public const string NAMESPACE = 'app.branding';

    /** The workspace's branding; an empty one on the console. */
    public function current(): Branding;
}
