<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

/**
 * What a tile shows, as texts in its reader's language and formats.
 *
 * @phpstan-type Row array{record: string|null, group: string|null, slot: int|null, cells: list<string>, numbers: list<float|null>, series?: list<string|null>}
 */
final readonly class TileContent
{
    /**
     * @param string                                    $object  whose records these are
     * @param string|null                               $value   of a number tile; empty when no record has one
     * @param list<array{label: string, numeric: bool}> $columns
     * @param list<Row>                                 $rows    record: its id, for a list of records; group: what
     *                                                           DashboardTiles::behind() takes for the records
     *                                                           counted, null when there is none to open; slot: the
     *                                                           color of a pie's slice, from 1, or TileChart::OTHER;
     *                                                           numbers: for each cell the number it writes, null for
     *                                                           a text or no value; series: of a chart with
     *                                                           several, for each cell what behind() takes with
     *                                                           the group, null when there is none to open
     * @param list<string>                              $totals  a table's last row, over every record: a cell
     *                                                           for each column after the first
     * @param int                                       $records how many records the tile is about
     * @param bool                                      $more    whether there are more rows than those given
     * @param TileChart|null                            $chart   null for the other types, and for values a chart
     *                                                           can't draw
     * @param string|null                               $group   behind(): the name of the group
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
        public ?TileChart $chart = null,
        public ?string $group = null,
    ) {
    }

    public function withChart(TileChart $chart): self
    {
        return new self($this->object, $this->objectLabel, $this->value, $this->columns, $this->rows, $this->totals, $this->records, $this->more, $chart, $this->group);
    }
}
