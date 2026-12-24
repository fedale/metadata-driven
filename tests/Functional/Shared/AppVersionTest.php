<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Module\User\Contract\UserManagerInterface;
use App\Shared\AppVersion;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * The application's version (docs/releasing.md): one file, read everywhere, shown to whoever runs
 * the application.
 */
final class AppVersionTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    private string $number;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->number = trim((string) file_get_contents(\dirname(__DIR__, 3).'/VERSION'));
    }

    public function testTheVersionIsTheFiles(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->number);
        self::assertSame($this->number, self::getContainer()->getParameter('app.version'));
        self::assertStringContainsString("\n## ".$this->number."\n", (string) file_get_contents(\dirname(__DIR__, 3).'/CHANGELOG.md'), 'The changelog says what the version brings.');

        self::assertSame('1.4.2', (string) new AppVersion('1.4.2'));
        self::assertSame('1.4.2 (3f2a91c)', (string) new AppVersion('1.4.2', '3f2a91c'));
    }

    public function testTheCommandPrintsIt(): void
    {
        self::assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        self::assertSame(0, $tester->run(['command' => 'system:version', '--short' => true]), $tester->getDisplay());
        self::assertSame($this->number, trim($tester->getDisplay()));
    }

    public function testTheFooterShowsItToWhoeverManagesTheModel(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.md-footer__version', 'v'.$this->number);
    }

    public function testNobodyElseSeesIt(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-footer__version');

        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-footer__version');
    }

    public function testTheConsoleShowsItOnceSignedIn(): void
    {
        self::createUser('olga@example.com');
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin('olga@example.com', true);
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('.md-footer__version');

        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);
        $this->client->request('GET', '/console');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.md-footer__version', 'v'.$this->number);
    }
}
