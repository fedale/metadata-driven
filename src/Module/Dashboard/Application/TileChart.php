<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

/**
 * What a chart draws: one value for each of its points, or one for each of its series there. The
 * same values are in the tile's table (TileContent), for who can't see the drawing.
 *
 * @phpstan-type Point array{label: string, value: float|null, text: string, group: string|null, slot: int|null}
 * @phpstan-type Series array{label: string, slot: int, values: list<array{value: float|null, text: string, series: string|null}>}
 */
final readonly class TileChart
{
    /** The slice of a pie, or the series, with everything the others leave out. */
    public const int OTHER = 0;

    /**
     * @param string       $value   what the values are: "Sum of Amount"
     * @param bool         $across  whether the bars go across the page, one under the other: the names of
     *                              a field's values need more room than those of the periods
     * @param list<Point>  $points
     * @param list<Series> $series  each with a value for each point, in their order; none for a chart
     *                              that draws the points' own. "series" is what behind() takes with the
     *                              point's group, null when there is none to open
     * @param string       $split   what the series are the values of: "Stage"
     * @param bool         $stacked whether the series add up to the points' own values, one on the other
     */
    public function __construct(
        public string $value,
        public bool $across,
        public array $points,
        public array $series = [],
        public string $split = '',
        public bool $stacked = false,
    ) {
    }
}
