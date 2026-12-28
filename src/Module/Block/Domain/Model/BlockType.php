<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Model;

/**
 * What a block of the workspace shows.
 */
enum BlockType: string
{
    case Menu = 'menu';
    case Text = 'text';
    /** A tile of a dashboard. */
    case Tile = 'tile';
}
