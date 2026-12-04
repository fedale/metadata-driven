<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared;

use App\Shared\Infrastructure\Workspace\HostWorkspaceUrls;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\Workspaces;
use PHPUnit\Framework\TestCase;

final class HostWorkspaceUrlsTest extends TestCase
{
    public function testAWorkspaceIsOnItsOwnHostTheDefaultOneOnTheBaseHost(): void
    {
        $urls = self::urls('https://app.example.com');

        self::assertSame('https://acme.app.example.com/invitation/abc', $urls->ofWorkspace(self::workspace('acme'), '/invitation/abc'));
        self::assertSame('https://app.example.com/', $urls->ofWorkspace(self::workspace('default')));
        self::assertSame('https://console.app.example.com/workspaces', $urls->ofConsole('/workspaces'));
    }

    public function testDefaultUriTellsTheSchemeAndThePort(): void
    {
        self::assertSame('http://acme.app.example.com:8000/x', self::urls('http://localhost:8000')->ofWorkspace(self::workspace('acme'), 'x'));
        self::assertSame('https://acme.app.example.com/', self::urls('https://localhost:443')->ofWorkspace(self::workspace('acme')));
    }

    public function testAVerifiedDomainIsLinkedOverHttpsWithoutThePort(): void
    {
        $urls = self::urls('http://localhost:8000');
        $acme = new Workspace('acme-id', 'acme', 'Acme', 1, 'data_acme', 'rbac_acme', true, domain: 'crm.acme.com');

        self::assertSame('https://crm.acme.com/invitation/abc', $urls->ofWorkspace($acme, '/invitation/abc'));
        self::assertSame('http://console.app.example.com:8000/', $urls->ofConsole(), 'The console keeps DEFAULT_URI\'s scheme and port.');
    }

    public function testAFailingDomainIsNotLinked(): void
    {
        $acme = new Workspace('acme-id', 'acme', 'Acme', 1, 'data_acme', 'rbac_acme', true, domain: 'crm.acme.com', domainFailing: true);

        self::assertSame('https://acme.app.example.com/', self::urls('https://app.example.com')->ofWorkspace($acme), 'Its record missing, the domain may have changed hands.');
    }

    public function testTheCurrentWorkspaces(): void
    {
        $current = new class implements CurrentWorkspace {
            public function isSelected(): bool
            {
                return true;
            }

            public function id(): string
            {
                return 'acme-id';
            }

            public function dataSchema(): string
            {
                return 'data_acme';
            }
        };
        $workspaces = new class implements Workspaces {
            public function bySlug(string $slug): ?Workspace
            {
                return null;
            }

            public function byId(string $id): ?Workspace
            {
                return 'acme-id' === $id ? new Workspace('acme-id', 'acme', 'Acme', 2, 'data_acme', 'rbac_acme', true) : null;
            }

            public function byDomain(string $domain): ?Workspace
            {
                return null;
            }

            public function all(): array
            {
                return [];
            }
        };

        self::assertSame('https://acme.app.example.com/notifications', (new HostWorkspaceUrls($current, $workspaces, 'app.example.com', 'default', 'console', 'https://app.example.com'))->ofCurrent('/notifications'));
    }

    private static function urls(string $defaultUri): HostWorkspaceUrls
    {
        return new HostWorkspaceUrls(self::createStub(CurrentWorkspace::class), self::createStub(Workspaces::class), 'app.example.com', 'default', 'console', $defaultUri);
    }

    private static function workspace(string $slug): Workspace
    {
        return new Workspace($slug.'-id', $slug, ucfirst($slug), 1, 'data_'.$slug, 'rbac_'.$slug, true);
    }
}
