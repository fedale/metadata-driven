<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\User\Session;

use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Infrastructure\Dbal\DbalSessionRegistry;

/**
 * The sessions' registry in PostgreSQL (core.app_user_session).
 */
final class DbalSessionRegistryTest extends SessionRegistryTestCase
{
    protected function registry(): SessionRegistry
    {
        return self::getContainer()->get(DbalSessionRegistry::class);
    }
}
