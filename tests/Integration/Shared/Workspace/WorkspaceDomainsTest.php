<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Workspace;

use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\Workspace\InvalidWorkspaceDomain;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceDomain;
use App\Shared\Workspace\WorkspaceDomains;
use App\Shared\Workspace\WorkspaceDomainState;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\FakeDomainVerifier;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

final class WorkspaceDomainsTest extends KernelTestCase
{
    use CreatesWorkspaces;

    private WorkspaceDomains $domains;
    private FakeDomainVerifier $dns;
    private Workspace $globex;
    private KernelInterface $testKernel;

    protected function setUp(): void
    {
        $this->testKernel = self::bootKernel();
        $container = self::getContainer();
        $this->domains = $container->get(WorkspaceDomains::class);
        $this->dns = $container->get(FakeDomainVerifier::class);
        $this->globex = self::createWorkspace($container, 'globex', 'Globex');
    }

    public function testASetDomainIsPendingUntilItsRecordIsFound(): void
    {
        $set = $this->domains->set($this->globex, ' CRM.Globex.TEST. ');

        self::assertSame('crm.globex.test', $set->domain);
        self::assertSame('_md-verify.crm.globex.test', $set->recordName());
        self::assertStringStartsWith('md-verify=', $set->token);
        self::assertSame(WorkspaceDomainState::Pending, $this->domains->verify($this->globex)?->state(new \DateTimeImmutable()));
        self::assertNull($this->registry()->bySlug('globex')?->domain, 'A pending domain does not answer.');

        $this->dns->publish($set->recordName(), 'someone-else');
        self::assertSame(WorkspaceDomainState::Pending, $this->domains->verify($this->globex)?->state(new \DateTimeImmutable()), 'Another token proves nothing.');

        $this->dns->publish($set->recordName(), $set->token);
        $verified = $this->domains->verify($this->globex);

        self::assertSame(WorkspaceDomainState::Verified, $verified->state(new \DateTimeImmutable()));
        self::assertSame('crm.globex.test', $this->registry()->bySlug('globex')?->domain);
        self::assertSame('globex', $this->registry()->byDomain('CRM.globex.test.')?->slug);
    }

    public function testAMissingRecordStartsTheGracePeriodAndAFoundOneEndsIt(): void
    {
        $set = $this->verified('crm.globex.test');
        $this->dns->withdraw($set->recordName());

        $failing = $this->domains->verify($this->globex);

        self::assertSame(WorkspaceDomainState::Failing, $failing?->state(new \DateTimeImmutable()));
        self::assertNotNull($this->registry()->byDomain('crm.globex.test'), 'Within the grace period it still answers.');

        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE core.workspace_domain SET failing_since = now() - INTERVAL '8 days' WHERE workspace_id = ?",
            [$this->globex->id],
        );
        self::assertSame(WorkspaceDomainState::Lapsed, $this->domains->of($this->globex)?->state(new \DateTimeImmutable()));
        self::assertNull($this->registry()->byDomain('crm.globex.test'));

        $this->dns->publish($set->recordName(), $set->token);
        self::assertSame(WorkspaceDomainState::Verified, $this->domains->verify($this->globex)?->state(new \DateTimeImmutable()));
        self::assertNotNull($this->registry()->byDomain('crm.globex.test'));
    }

    public function testANewDomainStartsOverWithANewToken(): void
    {
        $first = $this->verified('crm.globex.test');

        $second = $this->domains->set($this->globex, 'app.globex.test');

        self::assertNotSame($first->token, $second->token);
        self::assertNull($second->verifiedAt);
        self::assertSame($second->token, $this->domains->set($this->globex, 'app.globex.test')->token, 'Setting the same domain again keeps its token.');
    }

    public function testADomainIsOneWorkspacesOnly(): void
    {
        $this->domains->set($this->globex, 'crm.globex.test');
        $initech = self::createWorkspace(self::getContainer(), 'initech', 'Initech');

        $this->expectException(InvalidWorkspaceDomain::class);
        $this->domains->set($initech, 'crm.globex.test');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedDomains(): iterable
    {
        yield 'the base host' => ['localhost'];
        yield 'a subdomain of the base host' => ['globex.localhost'];
        yield 'an IPv4 address' => ['192.0.2.10'];
        yield 'an IPv6 address' => ['[2001:db8::1]'];
        yield 'one label' => ['intranet'];
        yield 'a URL' => ['https://crm.globex.test/'];
        yield 'a label starting with a hyphen' => ['-crm.globex.test'];
    }

    #[DataProvider('refusedDomains')]
    public function testRefuses(string $domain): void
    {
        $this->expectException(InvalidWorkspaceDomain::class);
        $this->domains->set($this->globex, $domain);
    }

    public function testAnInternationalDomainIsKeptInPunycode(): void
    {
        if (!\function_exists('idn_to_ascii')) {
            self::markTestSkipped('The intl extension converts it.');
        }

        self::assertSame('xn--caff-8oa.globex.test', $this->domains->set($this->globex, 'caffè.globex.test')->domain);
    }

    public function testRemovingTheDomainGivesTheSubdomainBack(): void
    {
        $this->verified('crm.globex.test');

        self::assertTrue($this->domains->remove($this->globex));
        self::assertFalse($this->domains->remove($this->globex));
        self::assertNull($this->registry()->bySlug('globex')?->domain);
    }

    public function testTheCommands(): void
    {
        $application = new Application($this->testKernel);

        $set = new CommandTester($application->find('workspace:domain:set'));
        self::assertSame(0, $set->execute(['slug' => 'globex', 'domain' => 'crm.globex.test']));
        $token = $this->domains->of($this->globex)?->token;
        self::assertIsString($token);
        self::assertStringContainsString('_md-verify.crm.globex.test', $set->getDisplay());
        self::assertStringContainsString($token, $set->getDisplay());
        self::assertSame(2, $set->execute(['slug' => 'globex', 'domain' => 'globex.localhost']), 'An invalid domain is refused.');

        $verify = new CommandTester($application->find('workspace:domain:verify'));
        self::assertSame(1, $verify->execute(['slug' => 'globex']), 'No record yet.');
        $this->dns->publish('_md-verify.crm.globex.test', $token);
        self::assertSame(0, $verify->execute(['slug' => 'globex']));

        $check = new CommandTester($application->find('workspace:domain:check'));
        self::assertSame(0, $check->execute([]));
        self::assertStringContainsString('verified', $check->getDisplay());

        $remove = new CommandTester($application->find('workspace:domain:remove'));
        self::assertSame(0, $remove->execute(['slug' => 'globex']));
        self::assertNull($this->domains->of($this->globex));
    }

    private function verified(string $domain): WorkspaceDomain
    {
        $set = $this->domains->set($this->globex, $domain);
        $this->dns->publish($set->recordName(), $set->token);
        $this->domains->verify($this->globex);

        return $set;
    }

    private function registry(): WorkspaceRegistry
    {
        return self::getContainer()->get(WorkspaceRegistry::class);
    }
}
