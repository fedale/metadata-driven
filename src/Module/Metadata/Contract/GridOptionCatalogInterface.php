<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Dto\GridOption;
use App\Shared\Message\Message;

/**
 * The options a grid view may give to its grid ("options: { show_export: false }"): the settings of
 * the grids, with the same names and the same checks. They belong to the module that draws the
 * grids, as the cell renderers do (GridRendererCatalogInterface).
 */
interface GridOptionCatalogInterface
{
    /** The one that opens the grid as a table, cards, a list or a board: a view's board has a say in it. */
    public const string RENDERER = 'renderer';

    /**
     * @return list<string>
     */
    public function names(): array;

    /**
     * For an editor to offer.
     *
     * @return list<GridOption>
     */
    public function options(): array;

    /**
     * @param string $name  one of names()
     * @param mixed  $value as written in the YAML
     *
     * @return list<string|Message> what is wrong with it, to show in the user's language; empty when it is valid
     */
    public function errors(string $name, mixed $value): array;

    /**
     * A valid value as the grid takes it: a list and the texts of the languages become one text.
     */
    public function compile(string $name, mixed $value): int|string|bool;
}
