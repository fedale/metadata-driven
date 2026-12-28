<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Dto\GridBoardDto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whether a board says how its grid opens: "no" and nothing said are not the same.
 */
final class GridBoardDtoTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool|null}>
     */
    public static function compiled(): iterable
    {
        yield 'a board' => [['opensAs' => 'board'], true];
        yield 'a table' => [['opensAs' => 'table'], false];
        yield 'nothing said' => [['opensAs' => null], null];
        // Stored before "opensAs", when a view that said nothing was kept as false.
        yield 'before, a board' => [['default' => true], true];
        yield 'before, nothing or no' => [['default' => false], null];
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider('compiled')]
    public function testReadsHowTheGridOpens(array $definition, ?bool $expected): void
    {
        self::assertSame($expected, GridBoardDto::fromCompiled(['groupBy' => 'stage'] + $definition)?->isDefault);
    }
}
