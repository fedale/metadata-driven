<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Record\Contract;

use App\Module\Record\Contract\Dto\RecordColumn;
use App\Module\Record\Contract\Dto\RecordPanel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The names other modules give their panels and columns on the record pages and grids.
 */
final class RecordExtensionsTest extends TestCase
{
    public function testAColumnsKeyCannotBeAFields(): void
    {
        // Field machine names never hold "__".
        self::assertSame('x__portal_access', (new RecordColumn('portal_access', 'Portal access'))->key());
    }

    public function testAPanelsFrameIsNamedAfterIt(): void
    {
        self::assertSame('record-panel-portal', (new RecordPanel('portal', 'Portal access', '/admin/portal/records/customer/1'))->frameId());
    }

    #[DataProvider('badNames')]
    public function testRefusesNamesThatWouldBreakTheirMarkup(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordColumn($name, 'Label');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badNames(): iterable
    {
        yield 'empty' => [''];
        yield 'a space' => ['portal access'];
        yield 'a capital' => ['Portal'];
        yield 'a quote' => ['portal"'];
    }

    public function testRefusesAPanelIdThatIsNoFrameName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordPanel('Portal Access', 'Portal access', '/');
    }
}
