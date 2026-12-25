<?php

declare(strict_types=1);

namespace App\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * tests/services.sh, sourced from a checkout with stand-ins of the commands it asks: they answer
 * for the main checkout, and for a git worktree nothing, as it has no services of its own.
 */
final class ServicesScriptTest extends TestCase
{
    private const string DATABASE = 'postgres://app:pa$HOME@127.0.0.1:5432/app?sslmode=disable&charset=utf8&serverVersion=17';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/services-'.bin2hex(random_bytes(4));
        $files = new Filesystem();
        $files->mkdir([$this->root.'/main', $this->root.'/worktree']);
        // As the Symfony CLI prints them: not quoted.
        $files->dumpFile($this->root.'/main/exports', "export DEFAULT_URI=https://127.0.0.1:8000/\nexport DATABASE_URL=".self::DATABASE."\n");
        $files->dumpFile($this->root.'/main/redis', "abc123\n");
        $files->dumpFile($this->root.'/bin/symfony', "#!/bin/sh\n[ ! -f exports ] || cat exports\n");
        $files->dumpFile($this->root.'/bin/docker', "#!/bin/sh\ncase \"$1\" in\n    compose) [ ! -f redis ] || cat redis ;;\n    inspect) echo '172.30.0.9 172.31.0.9 ' ;;\nesac\n");
        $files->dumpFile($this->root.'/bin/git', "#!/bin/sh\nprintf 'worktree %s\\nHEAD 1\\n\\nworktree %s\\n' '".$this->root."/main' '".$this->root."/worktree'\n");
        $files->chmod([$this->root.'/bin/symfony', $this->root.'/bin/docker', $this->root.'/bin/git'], 0o755);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testAUrlIsTakenWhole(): void
    {
        self::assertSame([self::DATABASE, 'redis://172.30.0.9:6379'], $this->addresses('main'));
    }

    public function testAWorktreeUsesTheServicesOfTheMainCheckout(): void
    {
        self::assertSame([self::DATABASE, 'redis://172.30.0.9:6379'], $this->addresses('worktree'));
    }

    public function testThePublishedPortOfRedisComesFirst(): void
    {
        file_put_contents($this->root.'/main/exports', "export REDIS_URL=redis://127.0.0.1:6379\n", \FILE_APPEND);

        self::assertSame([self::DATABASE, 'redis://127.0.0.1:6379'], $this->addresses('worktree'));
    }

    public function testTheEnvironmentWins(): void
    {
        self::assertSame(['postgres://mine', 'redis://mine'], $this->addresses('main', ['DATABASE_URL' => 'postgres://mine', 'REDIS_URL' => 'redis://mine']));
    }

    public function testNothingIsSetWithoutServices(): void
    {
        (new Filesystem())->remove([$this->root.'/main/exports', $this->root.'/main/redis']);

        self::assertSame(['', ''], $this->addresses('worktree'));
    }

    /**
     * @param array<string, string> $environment
     *
     * @return list<string> DATABASE_URL and REDIS_URL, as a program started after the script gets them
     */
    private function addresses(string $checkout, array $environment = []): array
    {
        // -u: as tests/parallel.sh sources it.
        $process = new Process(
            ['sh', '-uc', '. "$SCRIPT"; echo "$(printenv DATABASE_URL)"; echo "$(printenv REDIS_URL)"'],
            $this->root.'/'.$checkout,
            $environment + [
                'DATABASE_URL' => false,
                'REDIS_URL' => false,
                'SCRIPT' => \dirname(__DIR__, 2).'/services.sh',
                'PATH' => $this->root.'/bin:'.getenv('PATH'),
            ],
        );
        $process->mustRun();
        self::assertSame('', $process->getErrorOutput());

        return explode("\n", substr($process->getOutput(), 0, -1));
    }
}
