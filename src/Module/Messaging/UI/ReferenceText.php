<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI;

use App\Module\Messaging\Application\References;
use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Domain\Model\ReferenceTokens;

/**
 * The references as one writes them: "@Ada Smith" in the text area, and beside it, in a hidden
 * field, what each name stands for ({"@Ada Smith": "@[member:...]"}), put in its place when the
 * form comes back. The menu (the reference Stimulus controller) writes both.
 */
final readonly class ReferenceText
{
    private const int MAX_NAME = 80;
    /** Of the hidden field: far more than a message may name. */
    private const int MAX_FIELD = 50_000;

    public function __construct(
        private References $references,
    ) {
    }

    /** What the menu writes for one. */
    public static function typed(Reference $reference): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $reference->name) ?? $reference->name);

        return '@'.(mb_strlen($name) > self::MAX_NAME ? rtrim(mb_substr($name, 0, self::MAX_NAME - 1)).'…' : $name);
    }

    /**
     * A message's text, to edit it. What its writer may no longer see stays as it is kept.
     *
     * @return array{body: string, references: string} the two fields
     */
    public function toEdit(string $body): array
    {
        $names = [];
        foreach ($this->references->named($body) as $token => $reference) {
            $typed = $name = self::typed($reference);
            for ($i = 2; isset($names[$typed]); ++$i) {
                $typed = \sprintf('%s (%d)', $name, $i);
            }
            $names[$typed] = $token;
        }
        $typed = array_flip($names);
        // Before a letter the name would run into the word.
        $text = preg_replace_callback('/'.ReferenceTokens::PATTERN.'(?![\p{L}\p{N}_])/u', static fn (array $match): string => $typed[$match[0]] ?? $match[0], $body) ?? $body;

        return ['body' => $text, 'references' => [] === $names ? '' : json_encode($names, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)];
    }

    /**
     * The text to keep, from the two fields.
     */
    public static function toKeep(string $text, string $references): string
    {
        $names = [];
        $sent = \strlen($references) > self::MAX_FIELD ? null : json_decode($references, true);
        foreach (\is_array($sent) ? $sent : [] as $name => $token) {
            if (\is_string($name) && str_starts_with($name, '@') && \strlen($name) > 1 && \is_string($token) && ReferenceTokens::isToken($token)) {
                $names[$name] = $token;
            }
        }
        if ([] === $names) {
            return $text;
        }
        // The longest first: "@Ada Smith (2)" is not "@Ada Smith".
        uksort($names, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        $pattern = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), array_keys($names)));

        return preg_replace_callback('/(?:'.$pattern.')(?![\p{L}\p{N}_])/u', static fn (array $match): string => $names[$match[0]], $text) ?? $text;
    }
}
