<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Workspace;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Notification\Application\NotificationStore;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceDomains;
use App\Tests\Support\FakeDomainVerifier;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A verified domain's record gone missing: the workspace's super admins hear of it, once.
 */
final class DomainFailingNoticeTest extends KernelTestCase
{
    public function testTheSuperAdminsAreNotifiedOnceWhenTheRecordGoesMissing(): void
    {
        $container = self::getContainer();
        $users = $container->get(UserManagerInterface::class);
        $users->createUser('anna@example.com', 'correct horse battery staple');
        $users->createUser('bruno@example.com', 'correct horse battery staple');
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(RbacManagerInterface::class)->assign('anna@example.com', Permissions::SUPER_ADMIN_ROLE);
        $workspace = $container->get(WorkspaceRegistry::class)->bySlug('default');
        self::assertInstanceOf(Workspace::class, $workspace);
        $domains = $container->get(WorkspaceDomains::class);
        $dns = $container->get(FakeDomainVerifier::class);
        $set = $domains->set($workspace, 'crm.acme.test');
        $domains->verify($workspace);
        $store = $container->get(NotificationStore::class);
        self::assertSame(0, $store->unreadCount('anna@example.com'), 'A pending domain missing its record is no news.');

        $dns->publish($set->recordName(), $set->token);
        $domains->verify($workspace);
        $dns->withdraw($set->recordName());
        $domains->verify($workspace);
        $domains->verify($workspace);

        self::assertSame(1, $store->unreadCount('anna@example.com'), 'Once, when it goes missing.');
        self::assertSame(0, $store->unreadCount('bruno@example.com'), 'The super admins only.');
        $notice = $store->latest('anna@example.com', 1)[0];
        self::assertStringContainsString('crm.acme.test', $notice->title);
        self::assertStringContainsString($set->token, (string) $notice->text);
    }
}
