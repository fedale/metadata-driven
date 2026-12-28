<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

/**
 * A block where a text places it with a {block:name} token, for the modules that print those texts
 * (the layouts of the forms).
 */
interface BlockRendererInterface
{
    /**
     * @return string its HTML for whoever is signed in; empty when there is none of that name, or
     *                nothing in it for them
     */
    public function render(string $name): string;
}
