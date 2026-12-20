<?php

declare(strict_types=1);

namespace App\Module\Assistant\Domain;

/**
 * JSON of the Messages API read into PHP arrays, keeping it as it was: an empty object stays an
 * object (a tool call without arguments, an empty schema), so that it is sent back exactly as
 * the API gave it.
 */
final class ApiJson
{
    public static function decode(string $json): mixed
    {
        return self::arrays(json_decode($json, false, 512, \JSON_THROW_ON_ERROR));
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * A list of objects, each as an array keyed by name: the messages, their blocks.
     *
     * @return list<array<string, mixed>>
     */
    public static function objects(mixed $value): array
    {
        $items = [];
        foreach (\is_array($value) ? $value : [] as $item) {
            if (\is_array($item)) {
                $members = [];
                foreach ($item as $key => $member) {
                    $members[(string) $key] = $member;
                }
                $items[] = $members;
            }
        }

        return $items;
    }

    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $members = get_object_vars($value);

            return [] === $members ? new \stdClass() : array_map(self::arrays(...), $members);
        }
        if (\is_array($value)) {
            return array_map(self::arrays(...), $value);
        }

        return $value;
    }
}
