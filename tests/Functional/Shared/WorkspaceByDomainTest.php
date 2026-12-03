<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Shared\Infrastructure\Workspace\Domain\WorkspaceDomains;
use App\Shared\Workspace\Workspace;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\FakeDomainVerifier;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A workspace's own domain answers once verified, and its subdomain then redirects there.
 */
final class WorkspaceByDomainTest extends WebTestCase
{
    use CreatesWorkspaces;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAVerifiedDomainIsItsWorkspaces(): void
    {
        $this->verifiedDomain('crm.globex.test');

        $this->client->request('GET', '/', server: ['HTTP_HOST' => 'crm.globex.test']);

        self::assertResponseStatusCodeSame(302, 'Not a 404: the sign-in page.');
        self::assertResponseRedirects('/login');
    }

    public function testAPendingDomainDoesNotAnswer(): void
    {
        $container = self::getContainer();
        $container->get(WorkspaceDomains::class)->set(self::createWorkspace($container, 'globex', 'Globex'), 'crm.globex.test');

        $this->client->request('GET', '/', server: ['HTTP_HOST' => 'crm.globex.test']);

        self::assertResponseStatusCodeSame(302);
        self::assertResponseRedirects('/login', message: 'Any other host is the default workspace\'s, as before: no redirect to the domain.');
        $this->client->request('GET', '/login', server: ['HTTP_HOST' => 'globex.localhost']);
        self::assertResponseIsSuccessful('Its subdomain answers itself.');
    }

    public function testTheSubdomainRedirectsGetToTheDomain(): void
    {
        $this->verifiedDomain('crm.globex.test');

        $this->client->request('GET', '/login?next=%2Fpets', server: ['HTTP_HOST' => 'globex.localhost']);

        self::assertResponseStatusCodeSame(302, 'Temporary: no browser keeps it past the domain\'s removal.');
        self::assertResponseRedirects('https://crm.globex.test/login?next=%2Fpets');
    }

    public function testTheSubdomainStillServesAPost(): void
    {
        $this->verifiedDomain('crm.globex.test');

        $this->client->request('POST', '/login', server: ['HTTP_HOST' => 'globex.localhost']);

        self::assertNotSame(302, $this->client->getResponse()->getStatusCode(), 'A webhook posted to the old address keeps working.');
        self::assertNotSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testADomainNeverReachesTheConsole(): void
    {
        $this->verifiedDomain('crm.globex.test');

        $this->client->request('GET', '/console', server: ['HTTP_HOST' => 'crm.globex.test']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testAFailingDomainStillAnswersButNoLongerReceivesTheSubdomain(): void
    {
        $workspace = $this->verifiedDomain('crm.globex.test');
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE core.workspace_domain SET failing_since = now() - INTERVAL '1 day' WHERE workspace_id = ?",
            [$workspace->id],
        );

        $this->client->request('GET', '/login', server: ['HTTP_HOST' => 'globex.localhost']);
        self::assertResponseIsSuccessful('Its record missing, the domain may have changed hands: no token goes there.');

        $this->client->request('GET', '/login', server: ['HTTP_HOST' => 'crm.globex.test']);
        self::assertResponseIsSuccessful('Within the grace period, the domain itself still answers.');
    }

    public function testADomainLapsedPastTheGracePeriodNoLongerAnswers(): void
    {
        $workspace = $this->verifiedDomain('crm.globex.test');
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE core.workspace_domain SET failing_since = now() - INTERVAL '8 days' WHERE workspace_id = ?",
            [$workspace->id],
        );

        $this->client->request('GET', '/login', server: ['HTTP_HOST' => 'globex.localhost']);

        self::assertResponseIsSuccessful('The subdomain answers again, without redirecting.');
    }

    public function testASuspendedWorkspacesDomainIsNotFound(): void
    {
        $this->verifiedDomain('crm.globex.test');
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE core.workspace SET status = 'suspended' WHERE slug = 'globex'");

        $this->client->request('GET', '/', server: ['HTTP_HOST' => 'crm.globex.test']);

        self::assertResponseStatusCodeSame(404);
    }

    private function verifiedDomain(string $domain): Workspace
    {
        $container = self::getContainer();
        $workspace = self::createWorkspace($container, 'globex', 'Globex');
        $domains = $container->get(WorkspaceDomains::class);
        $set = $domains->set($workspace, $domain);
        $container->get(FakeDomainVerifier::class)->publish($set->recordName(), $set->token);
        $domains->verify($workspace);

        return $workspace;
    }
}
