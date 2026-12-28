<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

/**
 * Port implemented by Block: the blocks the layout of a form may place with a {block:name} token.
 */
interface LayoutBlocksInterface
{
    /**
     * @return array<string, string> label by name, sorted on the label
     */
    public function placeable(): array;
}
