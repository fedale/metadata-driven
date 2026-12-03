<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Domain;

/**
 * A domain a workspace can't take: not a host name, one of the installation's own, or another
 * workspace's.
 */
final class InvalidDomain extends \InvalidArgumentException
{
}
