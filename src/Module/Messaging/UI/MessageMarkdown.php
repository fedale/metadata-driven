<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI;

use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\UI\Markdown\ReferenceNode;
use App\Module\Messaging\UI\Markdown\ReferenceParser;
use App\Module\Messaging\UI\Markdown\ReferenceRenderer;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\HtmlRenderer;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * A member's message, from Markdown to HTML: raw HTML escaped, links to javascript: and the like
 * refused, a new line kept as one.
 *
 * An image is shown as its alternative text, never loaded: its server would learn who reads the
 * message, and when. A link leads anywhere, unlike the assistant's (AssistantMarkdown): a person
 * wrote it. A reference ("@[record:...]") shows what it names for the reader, whom the caller
 * asked References for.
 */
final readonly class MessageMarkdown
{
    private MarkdownParser $parser;
    private HtmlRenderer $renderer;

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
        $environment->addInlineParser(new ReferenceParser(), 100);
        $environment->addRenderer(ReferenceNode::class, new ReferenceRenderer());
        $this->parser = new MarkdownParser($environment);
        $this->renderer = new HtmlRenderer($environment);
    }

    /**
     * @param array<string, Reference> $references  what the text names, by token
     * @param string                   $unavailable shown for one that is not among them
     */
    public function toHtml(string $markdown, array $references = [], string $unavailable = ''): string
    {
        $document = $this->parser->parse($markdown);
        foreach ($document->iterator() as $node) {
            if ($node instanceof ReferenceNode) {
                $node->reference = $references[$node->token] ?? null;
                $node->unavailable = $unavailable;
            }
        }

        return (string) $this->renderer->renderDocument($document);
    }

    /**
     * The start of a message as plain text, on one line: in the list, in a quote. To be escaped as
     * any text.
     *
     * @param array<string, Reference> $references as toHtml()'s
     */
    public function excerpt(string $markdown, int $length = 120, array $references = [], string $unavailable = ''): string
    {
        // A reference cut in two would show its ids.
        $start = preg_replace('/@\[[^\]]*$/', '', mb_substr($markdown, 0, 1000)) ?? '';
        // A tag is a space: "one</p><p>two" is two words.
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $this->toHtml($start, $references, $unavailable))), \ENT_QUOTES | \ENT_HTML5);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)).'…' : $text;
    }
}
