<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * The style of a workspace's pages (docs/settings.md, "Branding"): a palette and a typeface, each
 * with its light and its dark version, as a set of --gv-* / --md-* token values in app.css under
 * <body data-md-style>; Studio and Ledger rearrange the page too (CSS grid only, the templates
 * unchanged). Standard is the application's own; the workspace's colour, when it has one, still
 * replaces the style's accent.
 */
enum PageStyle: string
{
    case Standard = 'standard';
    case Corporate = 'corporate';
    case Editorial = 'editorial';
    case Soft = 'soft';
    case Studio = 'studio';
    case Ledger = 'ledger';
}
