<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Portal;

use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Shared\Infrastructure\Workspace\ConfiguredPlans;
use App\Tests\Support\CreatesPortalCustomers;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The plan's portal_users (phase 5 of docs/internal/portal-plan.md): every portal identity
 * counted, whatever its status; past the limit no access is given, and a deactivated one keeps
 * its place until removed.
 */
final class PortalUserLimitTest extends KernelTestCase
{
    use CreatesPortalCustomers;

    protected function setUp(): void
    {
        self::bootKernel();
        // A plan of two portal users, as the workspace's default one.
        self::getContainer()->set(ConfiguredPlans::class, new ConfiguredPlans(['small' => ['label' => 'Small', 'portal_users' => 2]], 'small'));
        self::createCustomers(self::getContainer());
    }

    public function testNoAccessPastThePlansPortalUsers(): void
    {
        $container = self::getContainer();
        $access = $container->get(PortalAccess::class);
        $mario = $access->give('customer', self::createCustomer($container, 'Mario Rossi', 'mario@example.com'), 'a portal passphrase');
        $access->give('customer', self::createCustomer($container, 'Lucia Bianchi', 'lucia@example.com'));
        $third = self::createCustomer($container, 'Anna Verdi', 'anna@example.com');

        self::assertSame('portal.access.plan_full', $this->refusal(static fn () => $access->give('customer', $third)));

        // Deactivated, it keeps its place; removed, it frees it.
        $access->deactivate($mario);
        self::assertSame('portal.access.plan_full', $this->refusal(static fn () => $access->give('customer', $third)));
        $access->remove($mario);
        self::assertSame('anna@example.com', $access->give('customer', $third)->email());
    }

    /** The key of the refusal the call ends in. */
    private function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (PortalRefused $refused) {
            return $refused->text->key;
        }
        self::fail('No refusal.');
    }
}
