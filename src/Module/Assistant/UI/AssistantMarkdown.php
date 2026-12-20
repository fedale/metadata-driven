<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI;

use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * The assistant's replies, from Markdown to HTML: GitHub's flavour (its tables), raw HTML
 * escaped, links to javascript: and the like refused. The model writes them, so they are
 * treated as anyone's text.
 */
final class AssistantMarkdown
{
    private ?GithubFlavoredMarkdownConverter $converter = null;

    public function toHtml(string $markdown): string
    {
        $this->converter ??= new GithubFlavoredMarkdownConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 10,
        ]);

        return (string) $this->converter->convert($markdown);
    }
}
