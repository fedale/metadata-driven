<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

/**
 * What a chart draws: one value for each of its points. The same values are in the tile's table
 * (TileContent), for who can't see the drawing.
 */
final readonly class TileChart
{
    /** The slice of a pie with everything the others leave out. */
    public const int OTHER = 0;

    /**
     * @param string      $value  what the values are: "Sum of Amount"
     * @param bool        $across whether the bars go across the page, one under the other: the names of
     *                            a field's values need more room than those of the periods
     * @param list<Point> $points
     *
     * @phpstan-type Point array{label: string, value: float|null, text: string, group: string|null, slot: int|null}
     */
    public function __construct(
        public string $value,
        public bool $across,
        public array $points,
    ) {
    }
}
