<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use League\CommonMark\CommonMarkConverter;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The text of a block, from Markdown to HTML: its raw HTML escaped, links to javascript: and the like
 * refused, shallow nesting. Whoever arranges the pages must not run a script in others' sessions.
 */
final class BlockMarkdown implements ResetInterface
{
    private ?CommonMarkConverter $converter = null;

    /** @var array<string, string> what a page shows twice is made once */
    private array $made = [];

    public function toHtml(string $markdown): string
    {
        $this->converter ??= new CommonMarkConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 10,
        ]);

        return $this->made[$markdown] ??= (string) $this->converter->convert($markdown);
    }

    public function reset(): void
    {
        $this->made = [];
    }
}
