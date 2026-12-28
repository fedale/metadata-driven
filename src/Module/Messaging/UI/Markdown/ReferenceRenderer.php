<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Markdown;

use App\Module\Messaging\Contract\ReferenceKind;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\CommonMark\Util\Xml;

/**
 * A name leading to its page, or a name alone. Within a link someone wrote, a name alone: HTML has
 * no link in a link.
 */
final class ReferenceRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        if (!$node instanceof ReferenceNode) {
            throw new \InvalidArgumentException('Not a reference.');
        }
        $reference = $node->reference;
        if (null === $reference) {
            return new HtmlElement('span', ['class' => 'md-reference md-reference--none'], Xml::escape($node->unavailable));
        }
        $class = 'md-reference md-reference--'.$reference->kind->value;
        $name = Xml::escape((ReferenceKind::Member === $reference->kind ? '@' : '').$reference->name);
        for ($parent = $node->parent(); null !== $parent; $parent = $parent->parent()) {
            if ($parent instanceof Link) {
                return new HtmlElement('span', ['class' => $class], $name);
            }
        }
        $title = null === $reference->detail ? [] : ['title' => $reference->detail];

        return null === $reference->url
            ? new HtmlElement('span', ['class' => $class] + $title, $name)
            : new HtmlElement('a', ['class' => $class, 'href' => $reference->url] + $title, $name);
    }
}
