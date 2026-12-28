<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What the visual editors of the views, of the forms and of the blocks write (assets/grid_view/model.js,
 * assets/form_view/model.js, assets/form/model.js, assets/block/model.js), tested by node with
 * tests/JavaScript; skipped where there is no node, or not the packages of the importmap.
 */
final class ViewEditorModelsTest extends TestCase
{
    #[TestWith(['grid_view_model.test.mjs'])]
    #[TestWith(['form_view_model.test.mjs'])]
    #[TestWith(['form_model.test.mjs'])]
    #[TestWith(['block_model.test.mjs'])]
    public function testTheModelOfTheEditor(string $test): void
    {
        $root = \dirname(__DIR__, 2);
        $node = (new ExecutableFinder())->find('node');
        if (null === $node || !is_file($root.'/assets/vendor/yaml/yaml.index.js')) {
            self::markTestSkipped('It takes node, and "bin/console importmap:install".');
        }

        $process = new Process([$node, '--import', './tests/JavaScript/importmap.mjs', '--test', 'tests/JavaScript/'.$test], $root);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
    }
}
