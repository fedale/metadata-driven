<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Twig;

use App\Module\Block\Application\WorkspaceBlocks;
use App\Module\Block\Contract\BlockRendererInterface;
use Twig\Environment;

final readonly class BlockRenderer implements BlockRendererInterface
{
    public function __construct(
        private WorkspaceBlocks $blocks,
        private CurrentPage $page,
        private Environment $twig,
    ) {
    }

    public function render(string $name): string
    {
        $block = $this->blocks->placed($name, $this->page->context());

        return null === $block ? '' : $this->twig->render('block/_block.html.twig', ['block' => $block]);
    }
}
