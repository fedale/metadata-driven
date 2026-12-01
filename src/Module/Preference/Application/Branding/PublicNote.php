<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use League\CommonMark\CommonMarkConverter;

/**
 * The public note of a workspace's sign-in page, from Markdown to HTML: its raw HTML escaped, links
 * to javascript: and the like refused, shallow nesting. Read by anyone, written by an admin.
 */
final class PublicNote
{
    public function toHtml(string $markdown): string
    {
        $converter = new CommonMarkConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 10,
        ]);

        return (string) $converter->convert($markdown);
    }
}
