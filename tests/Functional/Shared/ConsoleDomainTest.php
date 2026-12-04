<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceDomains;
use App\Tests\Support\FakeDomainVerifier;
use App\Tests\Support\ReadsSystemAdminLog;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A workspace's own domain on the system console: set, verified, removed, each in the log.
 */
final class ConsoleDomainTest extends WebTestCase
{
    use ReadsSystemAdminLog;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One kernel for the whole test: the TXT records the test publishes live in its fake DNS
        // (the services are still reset between requests, so the log is read right after each).
        $this->client->disableReboot();
        self::createUser('olga@example.com');
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin('olga@example.com', true);
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);
    }

    public function testSetsVerifiesAndRemovesADomain(): void
    {
        $this->client->request('GET', '/console/workspaces/default');
        self::assertSelectorTextContains('#domain h2', 'Domain of its own');

        $this->client->submitForm('Set the domain', ['domain' => 'CRM.Acme.test']);
        self::assertResponseRedirects('/console/workspaces/default#domain', 303);
        $line = self::systemAdminLine('workspace.domain_set');
        self::assertSame(['domain' => 'crm.acme.test'], $line->context['details']);
        $crawler = $this->client->followRedirect();
        $token = $this->domains()->of($this->workspace())?->token;
        self::assertIsString($token);
        self::assertSelectorTextContains('#domain .md-badge', 'Waiting for its record');
        self::assertSame('_md-verify.crm.acme.test', $crawler->filter('#domain-record-name')->attr('value'));
        self::assertSame($token, $crawler->filter('#domain-record-value')->attr('value'));

        $this->client->submitForm('Verify now');
        // Read before the next request: the services, the log's handler included, are reset.
        self::assertSame('refused', self::systemAdminLine('workspace.domain_verified')->context['outcome']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'No TXT record _md-verify.crm.acme.test');

        self::getContainer()->get(FakeDomainVerifier::class)->publish('_md-verify.crm.acme.test', $token);
        $this->client->submitForm('Verify now');
        self::assertSame('done', self::systemAdminLine('workspace.domain_verified')->context['outcome']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#domain .md-badge', 'Verified');

        $this->client->submitForm('Remove the domain');
        self::assertSame(['domain' => 'crm.acme.test'], self::systemAdminLine('workspace.domain_removed')->context['details']);
        $this->client->followRedirect();
        self::assertNull($this->domains()->of($this->workspace()));
        self::assertSelectorNotExists('#domain .md-badge');
    }

    public function testRefusesTheInstallationsOwnHost(): void
    {
        $this->client->request('GET', '/console/workspaces/default');
        $this->client->submitForm('Set the domain', ['domain' => 'globex.localhost']);

        self::assertSame('refused', self::systemAdminLine('workspace.domain_set')->context['outcome']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'can\'t be this workspace\'s domain');
        self::assertNull($this->domains()->of($this->workspace()));
    }

    private function domains(): WorkspaceDomains
    {
        return self::getContainer()->get(WorkspaceDomains::class);
    }

    private function workspace(): Workspace
    {
        $workspace = self::getContainer()->get(WorkspaceRegistry::class)->bySlug('default');
        self::assertInstanceOf(Workspace::class, $workspace);

        return $workspace;
    }
}
