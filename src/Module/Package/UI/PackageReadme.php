<?php

declare(strict_types=1);

namespace App\Module\Package\UI;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;

/**
 * A package's README, from Markdown to HTML: anyone's text, shown before the package is
 * installed. Raw HTML is escaped; an image is its alternative text, never loaded from another
 * host; a link goes to an https address, or is shown as its text (a relative one has nowhere to
 * go here). Its headings go under the page's.
 */
final class PackageReadme
{
    private ?MarkdownConverter $converter = null;

    public function toHtml(string $markdown): string
    {
        return (string) $this->converter()->convert($markdown);
    }

    private function converter(): MarkdownConverter
    {
        if (null === $this->converter) {
            $environment = new Environment(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 20]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new GithubFlavoredMarkdownExtension());
            $environment->addEventListener(DocumentParsedEvent::class, self::adapt(...));
            $this->converter = new MarkdownConverter($environment);
        }

        return $this->converter;
    }

    private static function adapt(DocumentParsedEvent $event): void
    {
        // Listed first: replacing a node while walking the tree would lose the way.
        foreach (iterator_to_array($event->getDocument()->iterator(), false) as $node) {
            if ($node instanceof Heading) {
                $node->setLevel(min(6, $node->getLevel() + 2));
            } elseif ($node instanceof Image || ($node instanceof Link && !str_starts_with(strtolower($node->getUrl()), 'https://'))) {
                foreach ($node->children() as $child) {
                    $node->insertBefore($child);
                }
                $node->detach();
            } elseif ($node instanceof Link) {
                $node->data->set('attributes/rel', 'noopener noreferrer nofollow');
            }
        }
    }
}
