<?php

declare(strict_types=1);

namespace App\Shared\Spreadsheet;

/**
 * A table to download, for a spreadsheet to open: a header, then rows of texts and numbers. What is a
 * number is told by its type and never guessed from a text: "00184" is a postal code, "1.234" may be a
 * thousand and more.
 */
final readonly class Sheet
{
    /**
     * @param list<string>                  $columns
     * @param list<list<string|float|null>> $rows    null: an empty cell
     */
    public function __construct(
        public array $columns,
        public array $rows,
    ) {
    }

    /**
     * Commas, a point for the decimals, UTF-8 with the mark Excel looks for.
     */
    public function toCsv(): string
    {
        $handle = fopen('php://temp', 'r+') ?: throw new \RuntimeException('No temporary file for the CSV.');
        foreach ([$this->columns, ...$this->rows] as $row) {
            fputcsv($handle, array_map(static fn (string|float|null $cell): string => \is_float($cell) ? self::number($cell) : self::harmless($cell ?? ''), $row), escape: '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF".$csv;
    }

    /**
     * An Excel workbook of one sheet, its header in bold.
     */
    public function toXlsx(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx') ?: throw new \RuntimeException('No temporary file for the workbook.');
        try {
            $zip = new \ZipArchive();
            if (true !== $zip->open($path, \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException('The workbook cannot be written.');
            }
            foreach ($this->parts() as $name => $xml) {
                $zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.$xml);
            }
            $zip->close();

            return file_get_contents($path) ?: throw new \RuntimeException('The workbook cannot be read back.');
        } finally {
            unlink($path);
        }
    }

    /**
     * @return array<string, string> the files of the workbook (Office Open XML), without their XML declaration
     */
    private function parts(): array
    {
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relations = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';

        $rows = '';
        foreach ([$this->columns, ...$this->rows] as $i => $row) {
            $rows .= '<row>'.implode('', array_map(static fn (string|float|null $cell): string => self::cell($cell, 0 === $i), $row)).'</row>';
        }

        return [
            '[Content_Types].xml' => '<Types xmlns="'.$package.'/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="'.$type.'.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="'.$type.'.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="'.$type.'.styles+xml"/></Types>',
            '_rels/.rels' => '<Relationships xmlns="'.$package.'/relationships"><Relationship Id="rId1" Type="'.$relations.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="'.$main.'" xmlns:r="'.$relations.'"><sheets><sheet name="Export" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="'.$package.'/relationships"><Relationship Id="rId1" Type="'.$relations.'/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="'.$relations.'/styles" Target="styles.xml"/></Relationships>',
            // The second style is the header's: bold.
            'xl/styles.xml' => '<styleSheet xmlns="'.$main.'"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="'.$main.'"><sheetData>'.$rows.'</sheetData></worksheet>',
        ];
    }

    private static function cell(string|float|null $cell, bool $header): string
    {
        $style = $header ? ' s="1"' : '';
        if (null === $cell || '' === $cell) {
            return '<c'.$style.'/>';
        }
        if (\is_float($cell)) {
            return '<c><v>'.self::number($cell).'</v></c>';
        }
        // The control characters XML has no way to write.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', mb_scrub($cell, 'UTF-8'));

        return '<c'.$style.' t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($text, \ENT_QUOTES | \ENT_XML1, 'UTF-8').'</t></is></c>';
    }

    /** With a point, at most six decimals, and no zeros after them. */
    private static function number(float $number): string
    {
        $text = rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');

        return '-0' === $text ? '0' : $text;
    }

    /**
     * A text a spreadsheet would run as a formula, as anyone who writes a record could make it, gets an
     * apostrophe before it. A phone number (+39 06 1234) is left as it is. A workbook needs none of it:
     * its cells say that they are texts.
     */
    private static function harmless(string $text): string
    {
        $runs = 1 === preg_match('/^[=@\t\r]/', $text) || 1 === preg_match('/^[+-](?![\d\s().\/-]*$)/D', $text);

        return $runs ? "'".$text : $text;
    }
}
