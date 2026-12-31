<?php

declare(strict_types=1);

namespace App\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * What docker/standalone/telaium-env gives a container of the public image's stack: the secrets
 * made by its first start, and the address worked out from TELAIUM_HOST.
 */
final class StandaloneStackTest extends TestCase
{
    private string $secrets;

    protected function setUp(): void
    {
        $this->secrets = (new Filesystem())->tempnam(sys_get_temp_dir(), 'secrets');
        file_put_contents($this->secrets, "APP_SECRET=abc\nAPP_DB_PASSWORD=0f0f\nPOSTGRES_PASSWORD=superuser\nWORKFLOW_SECRETS_KEY=a+/b==\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->secrets);
    }

    public function testOnThisComputerItNeedsNoSetting(): void
    {
        $env = $this->env([]);

        self::assertSame('abc', $env['APP_SECRET']);
        self::assertSame('a+/b==', $env['WORKFLOW_SECRETS_KEY']);
        self::assertSame('postgresql://app:0f0f@database:5432/app?serverVersion=17&charset=utf8', $env['DATABASE_URL']);
        self::assertSame(['http://localhost', 'localhost', 'http://localhost, http://*.localhost'], [$env['DEFAULT_URI'], $env['WORKSPACE_BASE_HOST'], $env['SERVER_NAME']]);
        self::assertArrayNotHasKey('POSTGRES_PASSWORD', $env);
        self::assertSame('http://localhost:8080', $this->env(['HTTP_PORT' => '8080'])['DEFAULT_URI']);
    }

    public function testANameOfItsOwnIsServedOverHttpsWithItsConsole(): void
    {
        $env = $this->env(['TELAIUM_HOST' => 'crm.example.com']);

        self::assertSame(['https://crm.example.com', 'crm.example.com', 'crm.example.com, console.crm.example.com'], [$env['DEFAULT_URI'], $env['WORKSPACE_BASE_HOST'], $env['SERVER_NAME']]);
    }

    public function testTheKeyOfOpenIdConnectStaysOnItsLine(): void
    {
        $key = '-----BEGIN PRIVATE KEY-----\nMIIab+/=\n-----END PRIVATE KEY-----';
        file_put_contents($this->secrets, 'OIDC_SIGNING_KEY='.$key."\n", \FILE_APPEND);

        self::assertSame($key, $this->env([])['OIDC_SIGNING_KEY']);
        self::assertSame('/run/mine.pem', $this->env(['OIDC_SIGNING_KEY' => '/run/mine.pem'])['OIDC_SIGNING_KEY']);
    }

    public function testWhatIsSetWins(): void
    {
        $env = $this->env(['APP_SECRET' => 'mine', 'DEFAULT_URI' => 'https://example.com:8443', 'FRANKENPHP_CONFIG' => '', 'WORKFLOW_SECRETS_KEY' => '']);

        self::assertSame(['mine', 'https://example.com:8443', '', 'a+/b=='], [$env['APP_SECRET'], $env['DEFAULT_URI'], $env['FRANKENPHP_CONFIG'], $env['WORKFLOW_SECRETS_KEY']]);
    }

    public function testAnyOtherStackIsLeftAsItIs(): void
    {
        $env = $this->env(['TELAIUM_SECRETS_FILE' => $this->secrets.'.none']);

        self::assertArrayNotHasKey('APP_SECRET', $env);
        self::assertArrayNotHasKey('SERVER_NAME', $env);
    }

    /**
     * @param array<string, string> $given
     *
     * @return array<string, string>
     */
    private function env(array $given): array
    {
        // env -i: nothing of the environment of the tests.
        $given += ['TELAIUM_SECRETS_FILE' => $this->secrets, 'PATH' => '/usr/bin:/bin'];
        $process = new Process(['env', '-i', ...array_map(static fn (string $name, string $value): string => $name.'='.$value, array_keys($given), $given), 'sh', '-euc', '. docker/standalone/telaium-env; env'], \dirname(__DIR__, 3));
        $env = [];
        foreach (explode("\n", trim($process->mustRun()->getOutput())) as $line) {
            [$name, $value] = explode('=', $line, 2);
            $env[$name] = $value;
        }

        return $env;
    }
}
