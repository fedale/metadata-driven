<?php

declare(strict_types=1);

namespace App\Shared\Workspace;

/**
 * A domain a workspace can't take: not a host name, one of the installation's own, or another
 * workspace's.
 */
final class InvalidWorkspaceDomain extends \InvalidArgumentException
{
}
