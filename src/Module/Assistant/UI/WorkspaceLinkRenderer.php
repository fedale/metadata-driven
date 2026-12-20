<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI;

use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\LinkRenderer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

/**
 * The links of the assistant's replies: one to the workspace (a path of its own, or its host) as
 * CommonMark renders it; one anywhere else as its text, not clickable, its address (a web one)
 * in the title to be read. Text the model read could steer it to write a link whose address carries the
 * conversation's data away, and a click would send them.
 */
final class WorkspaceLinkRenderer implements NodeRendererInterface, ConfigurationAwareInterface
{
    private readonly LinkRenderer $inner;

    public function __construct(
        private readonly string $host,
    ) {
        $this->inner = new LinkRenderer();
    }

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->inner->setConfiguration($configuration);
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable
    {
        if (!$node instanceof Link) {
            throw new \InvalidArgumentException('Only links are rendered here.');
        }
        $url = $node->getUrl();
        if (self::ours($url, $this->host)) {
            return $this->inner->render($node, $childRenderer);
        }
        // The address in the title when it is a web one; a javascript: or data: one is not shown.
        $attributes = ['class' => 'md-assistant__link'];
        if (1 === preg_match('~^https?://~i', $url)) {
            $attributes['title'] = $url;
        }

        return new HtmlElement('span', $attributes, $childRenderer->renderNodes($node->children()));
    }

    /**
     * A path of the workspace (no scheme, no host), or an http(s) address on its host.
     */
    public static function ours(string $url, string $host): bool
    {
        if (str_contains($url, '\\') || str_starts_with($url, '//') || '' === $host) {
            return false;
        }
        $parts = parse_url($url);
        if (false === $parts) {
            return false;
        }
        if (!isset($parts['scheme'])) {
            return !isset($parts['host']);
        }

        return \in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && isset($parts['host']) && 0 === strcasecmp($parts['host'], $host)
            && !isset($parts['user']) && !isset($parts['pass']);
    }
}
