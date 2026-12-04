<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Shared\Workspace\WorkspaceDomains;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\FakeDomainVerifier;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The web server's "ask" before issuing a certificate on demand: yes for a domain a workspace
 * answers on, no for any other.
 */
final class DomainAllowedTest extends WebTestCase
{
    use CreatesWorkspaces;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAnswersForADomainAWorkspaceAnswersOn(): void
    {
        $this->domain('crm.globex.test', verified: true);

        $this->client->request('GET', '/_domain-allowed?domain=crm.globex.test', server: ['HTTP_HOST' => 'localhost']);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/_domain-allowed?domain=CRM.globex.test.', server: ['HTTP_HOST' => '127.0.0.1']);
        self::assertResponseStatusCodeSame(200, 'On any host, the name in any case.');
    }

    public function testRefusesAnyOtherName(): void
    {
        $this->domain('crm.globex.test', verified: false);

        foreach (['crm.globex.test', 'evil.example.com', 'localhost', ''] as $domain) {
            $this->client->request('GET', '/_domain-allowed', ['domain' => $domain], server: ['HTTP_HOST' => 'localhost']);
            self::assertResponseStatusCodeSame(404, $domain);
        }
        $this->client->request('GET', '/_domain-allowed', server: ['HTTP_HOST' => 'localhost']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testRefusesASuspendedWorkspacesDomain(): void
    {
        $this->domain('crm.globex.test', verified: true);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE core.workspace SET status = 'suspended' WHERE slug = 'globex'");

        $this->client->request('GET', '/_domain-allowed?domain=crm.globex.test', server: ['HTTP_HOST' => 'localhost']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnswersGetOnly(): void
    {
        $this->client->request('POST', '/_domain-allowed?domain=crm.globex.test', server: ['HTTP_HOST' => 'localhost']);

        self::assertResponseStatusCodeSame(405);
    }

    private function domain(string $domain, bool $verified): void
    {
        $container = self::getContainer();
        $workspace = self::createWorkspace($container, 'globex', 'Globex');
        $domains = $container->get(WorkspaceDomains::class);
        $set = $domains->set($workspace, $domain);
        if ($verified) {
            $container->get(FakeDomainVerifier::class)->publish($set->recordName(), $set->token);
            $domains->verify($workspace);
        }
    }
}
