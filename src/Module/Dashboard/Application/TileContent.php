<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

/**
 * What a tile shows, as texts in its reader's language and formats.
 */
final readonly class TileContent
{
    /**
     * @param string                                                $object  whose records these are
     * @param string|null                                           $value   of a number tile; empty when no record has one
     * @param list<array{label: string, numeric: bool}>             $columns
     * @param list<array{record: string|null, cells: list<string>}> $rows    record: its id, for a tile of records
     * @param list<string>                                          $totals  a table's last row, over every record: a cell
     *                                                                       for each column after the first
     * @param int                                                   $records how many records the tile is about
     * @param bool                                                  $more    whether there are more rows than those given
     */
    public function __construct(
        public string $object,
        public string $objectLabel,
        public ?string $value = null,
        public array $columns = [],
        public array $rows = [],
        public array $totals = [],
        public int $records = 0,
        public bool $more = false,
    ) {
    }
}
