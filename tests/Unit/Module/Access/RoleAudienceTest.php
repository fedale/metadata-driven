<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Access;

use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleAudience;
use PHPUnit\Framework\TestCase;

final class RoleAudienceTest extends TestCase
{
    public function testAPortalIdentifierIsThePortalsAudience(): void
    {
        self::assertSame(RoleAudience::Portal, RoleAudience::of('portal:0193d0c4-0000-7000-8000-000000000000'));
        self::assertSame(RoleAudience::Members, RoleAudience::of('ada@example.com'));
    }

    public function testThePortalIsGivenRecordsAndFieldsOnly(): void
    {
        self::assertTrue(RoleAudience::Portal->allows(Permissions::record('order', RecordAction::Read)));
        self::assertTrue(RoleAudience::Portal->allows(Permissions::field('order', 'total', FieldAction::Read)));
        foreach ([Permissions::PORTAL, Permissions::ROLES, Permissions::API_TOKENS, Permissions::workflowRun('0193d0c4-0000-7000-8000-000000000000')] as $permission) {
            self::assertFalse(RoleAudience::Portal->allows($permission), $permission);
            self::assertTrue(RoleAudience::Members->allows($permission), $permission);
        }
    }
}
