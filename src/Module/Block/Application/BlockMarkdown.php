<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use League\CommonMark\CommonMarkConverter;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The text of a block, from Markdown to HTML: its raw HTML escaped, links to javascript: and the like
 * refused, shallow nesting. Whoever arranges the pages must not run a script in others' sessions.
 *
 * A {block:name} token places a block where it has a paragraph to itself, alone or with others; anywhere
 * else it stays the text it is, as a block can't be inside a sentence.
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

    /**
     * The HTML around the blocks it places: at the odd places, their names.
     *
     * @return list<string>
     */
    public function parts(string $markdown): array
    {
        $token = trim(ViewDefinitionDto::BLOCK_TOKEN_PATTERN, '/');
        $parts = [];
        $html = '';
        foreach (preg_split('/<p>((?:\s*'.str_replace('(', '(?:', $token).')+\s*)<\/p>/', $this->toHtml($markdown), flags: \PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
            if (0 === $i % 2) {
                $html .= $part;
                continue;
            }
            foreach (ViewDefinitionDto::blockTokens($part) as $name) {
                $parts = [...$parts, $html, $name];
                $html = '';
            }
        }

        return [...$parts, $html];
    }

    /**
     * @return list<string> the names of the blocks it places
     */
    public function placed(string $markdown): array
    {
        return array_values(array_filter($this->parts($markdown), static fn (int $i): bool => 1 === $i % 2, \ARRAY_FILTER_USE_KEY));
    }

    public function reset(): void
    {
        $this->made = [];
    }
}
