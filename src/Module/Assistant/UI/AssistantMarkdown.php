<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * The assistant's replies, from Markdown to HTML: GitHub's flavour (its tables), raw HTML
 * escaped, links to javascript: and the like refused. The model writes them, so they are
 * treated as anyone's text.
 *
 * An image is shown as its alternative text, never loaded: text the model read (a record, a
 * tool's result) could steer it to write one whose address carries the conversation's data to
 * another host, which the browser would fetch with no click. A link leads to the workspace only
 * (WorkspaceLinkRenderer): one elsewhere is shown as its text, for the same reason.
 */
final class AssistantMarkdown
{
    /** @var array<string, MarkdownConverter> by the workspace's host */
    private array $converters = [];

    /**
     * @param string $host the workspace's host, the only one links may lead to
     */
    public function toHtml(string $markdown, string $host): string
    {
        $host = strtolower($host);
        if (!isset($this->converters[$host])) {
            $environment = new Environment([
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 10,
            ]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new GithubFlavoredMarkdownExtension());
            $environment->addRenderer(Image::class, new class implements NodeRendererInterface {
                public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
                {
                    return $childRenderer->renderNodes($node->children());
                }
            }, 10);
            $environment->addRenderer(Link::class, new WorkspaceLinkRenderer($host), 10);
            $this->converters[$host] = new MarkdownConverter($environment);
        }

        return (string) $this->converters[$host]->convert($markdown);
    }
}
