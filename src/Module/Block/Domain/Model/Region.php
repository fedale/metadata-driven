<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Model;

/**
 * A place of the page that takes blocks, any of them (docs/architecture.md, "Blocks").
 */
enum Region: string
{
    case Header = 'header';
    case Sidebar = 'sidebar';
    case ContentTop = 'content_top';
    case ContentBottom = 'content_bottom';
    case Footer = 'footer';

    /** The header is a row of links: a tile of a dashboard would not fit in it. */
    public function hasRoom(): bool
    {
        return self::Header !== $this;
    }
}
