<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * A member's message, from Markdown to HTML: raw HTML escaped, links to javascript: and the like
 * refused, a new line kept as one.
 *
 * An image is shown as its alternative text, never loaded: its server would learn who reads the
 * message, and when. A link leads anywhere, unlike the assistant's (AssistantMarkdown): a person
 * wrote it.
 */
final readonly class MessageMarkdown
{
    private MarkdownConverter $converter;

    public function __construct()
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 10,
            'max_delimiters_per_line' => 200,
            'renderer' => ['soft_break' => "<br>\n"],
            // No host is ours here: every full address opens in a tab of its own.
            'external_link' => ['internal_hosts' => [], 'open_in_new_window' => true, 'nofollow' => 'external', 'noopener' => 'external', 'noreferrer' => 'external'],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $environment->addExtension(new ExternalLinkExtension());
        $environment->addRenderer(Image::class, new class implements NodeRendererInterface {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                return $childRenderer->renderNodes($node->children());
            }
        }, 10);
        $this->converter = new MarkdownConverter($environment);
    }

    public function toHtml(string $markdown): string
    {
        return (string) $this->converter->convert($markdown);
    }

    /**
     * The start of a message as plain text, on one line: in the list, in a quote. To be escaped as
     * any text.
     */
    public function excerpt(string $markdown, int $length = 120): string
    {
        // A tag is a space: "one</p><p>two" is two words.
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $this->toHtml(mb_substr($markdown, 0, 1000)))), \ENT_QUOTES | \ENT_HTML5);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)).'…' : $text;
    }
}
