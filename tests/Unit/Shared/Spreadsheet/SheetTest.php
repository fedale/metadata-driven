<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Spreadsheet;

use App\Shared\Spreadsheet\Sheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SheetTest extends TestCase
{
    public function testACsvHasItsNumbersWithAPoint(): void
    {
        $sheet = new Sheet(['Name', 'Amount'], [['Rossi, "Mario"', 1234.5], ['00184', 3000.0], ['none', null], ['small', -0.0000001]]);

        self::assertSame("\xEF\xBB\xBFName,Amount\n\"Rossi, \"\"Mario\"\"\",1234.5\n00184,3000\nnone,\nsmall,0\n", $sheet->toCsv());
    }

    #[DataProvider('texts')]
    public function testACsvRunsNoFormula(string $text, string $written): void
    {
        self::assertSame("\xEF\xBB\xBFName\n".$written."\n", (new Sheet(['Name'], [[$text]]))->toCsv());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a formula' => ['=1+1', "'=1+1"];
        yield 'one after a sign' => ['+cmd()', "'+cmd()"];
        yield 'an old function' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'a phone number' => ['+39061234', '+39061234'];
        yield 'a negative number' => ['-12.5', '-12.5'];
    }

    public function testAWorkbookTellsNumbersFromTexts(): void
    {
        $sheet = (new Sheet(['Name', 'Amount'], [['00184', 1234.5], ['1.234', null], ["a <b> & \x01c", 2.0]]))->toXlsx();
        $path = tempnam(sys_get_temp_dir(), 'sheet');
        self::assertIsString($path);
        file_put_contents($path, $sheet);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $xml = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            $document = new \DOMDocument();
            self::assertTrue($document->loadXML((string) $zip->getFromName($name)), $name);
            $xml[$name] = $document;
        }
        $zip->close();
        unlink($path);

        self::assertArrayHasKey('[Content_Types].xml', $xml);
        $cells = [];
        foreach ($xml['xl/worksheets/sheet1.xml']->getElementsByTagName('c') as $cell) {
            $cells[] = [$cell->getAttribute('t'), $cell->textContent];
        }
        self::assertSame([
            ['inlineStr', 'Name'], ['inlineStr', 'Amount'],
            ['inlineStr', '00184'], ['', '1234.5'],
            ['inlineStr', '1.234'], ['', ''],
            ['inlineStr', 'a <b> & c'], ['', '2'],
        ], $cells);
    }
}
