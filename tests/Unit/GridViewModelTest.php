<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The YAML the visual editor of a grid view writes (assets/grid_view/model.js), tested by node with
 * tests/JavaScript/grid_view_model.test.mjs; skipped where there is no node, or not the packages of the
 * importmap.
 */
final class GridViewModelTest extends TestCase
{
    public function testTheModelOfTheEditor(): void
    {
        $root = \dirname(__DIR__, 2);
        $node = (new ExecutableFinder())->find('node');
        if (null === $node || !is_file($root.'/assets/vendor/yaml/yaml.index.js')) {
            self::markTestSkipped('It takes node, and "bin/console importmap:install".');
        }

        $process = new Process([$node, '--import', './tests/JavaScript/importmap.mjs', '--test', 'tests/JavaScript/grid_view_model.test.mjs'], $root);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
    }
}
