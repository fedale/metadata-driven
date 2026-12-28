<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Model;

use App\Module\Messaging\Contract\ReferenceKind;

/**
 * The references in the text of a message: "@[<kind>:<id>]", ids in lower case.
 */
final class ReferenceTokens
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** Without delimiters. A record's key is a UUID or an integer. */
    public const string PATTERN = '@\[(?:(?:member|object|view|dashboard|workflow):'.self::UUID.'|record:'.self::UUID.':(?:'.self::UUID.'|-?[0-9]{1,19}))\]';

    /**
     * @return array<string, list<string>> kind => the ids named, each once
     */
    public static function in(string ...$texts): array
    {
        $ids = [];
        foreach ($texts as $text) {
            preg_match_all('/'.self::PATTERN.'/', $text, $matches);
            foreach ($matches[0] as $token) {
                [$kind, $id] = explode(':', substr($token, 2, -1), 2);
                $ids[$kind][$id] = $id;
            }
        }

        return array_map(array_values(...), $ids);
    }

    /**
     * @return list<string> the ids of the members mentioned
     */
    public static function members(string $text): array
    {
        return self::in($text)[ReferenceKind::Member->value] ?? [];
    }

    public static function isToken(string $text): bool
    {
        return 1 === preg_match('/^'.self::PATTERN.'$/D', $text);
    }
}
