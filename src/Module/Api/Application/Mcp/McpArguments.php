<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Mcp;

/**
 * A tool's arguments checked against its input schema, the keywords the tools use only (type,
 * properties, required, additionalProperties, enum, minimum, maximum, maxLength, items,
 * minItems, maxItems): what the assistant is told to correct, each problem by its path.
 */
final class McpArguments
{
    /**
     * @param array<mixed> $schema
     *
     * @return list<string> the problems, none when the arguments fit
     */
    public static function problems(array $schema, mixed $value, string $path = 'arguments'): array
    {
        $type = $schema['type'] ?? null;
        if (\is_string($type) && !self::isOfType($value, $type)) {
            return [\sprintf('%s: a value of type %s is expected.', $path, $type)];
        }
        $problems = [];
        if (isset($schema['enum']) && \is_array($schema['enum']) && !\in_array($value, $schema['enum'], true)) {
            $problems[] = \sprintf('%s: one of %s.', $path, implode(', ', array_map(static fn (mixed $v): string => json_encode($v, \JSON_THROW_ON_ERROR), $schema['enum'])));
        }
        if ((\is_int($value) || \is_float($value)) && isset($schema['minimum']) && $value < $schema['minimum']) {
            $problems[] = \sprintf('%s: %s at least.', $path, json_encode($schema['minimum'], \JSON_THROW_ON_ERROR));
        }
        if ((\is_int($value) || \is_float($value)) && isset($schema['maximum']) && $value > $schema['maximum']) {
            $problems[] = \sprintf('%s: %s at most.', $path, json_encode($schema['maximum'], \JSON_THROW_ON_ERROR));
        }
        if (\is_string($value) && \is_int($schema['maxLength'] ?? null) && mb_strlen($value) > $schema['maxLength']) {
            $problems[] = \sprintf('%s: %d characters at most.', $path, $schema['maxLength']);
        }
        if (\is_array($value) && array_is_list($value) && 'array' === $type) {
            if (\is_int($schema['minItems'] ?? null) && \count($value) < $schema['minItems']) {
                $problems[] = \sprintf('%s: %d items at least.', $path, $schema['minItems']);
            }
            if (\is_int($schema['maxItems'] ?? null) && \count($value) > $schema['maxItems']) {
                $problems[] = \sprintf('%s: %d items at most.', $path, $schema['maxItems']);
            }
            if (\is_array($schema['items'] ?? null)) {
                foreach ($value as $i => $item) {
                    array_push($problems, ...self::problems($schema['items'], $item, \sprintf('%s[%d]', $path, $i)));
                }
            }
        }
        if ('object' === $type && \is_array($value)) {
            $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach (\is_array($schema['required'] ?? null) ? $schema['required'] : [] as $required) {
                if (\is_string($required) && !\array_key_exists($required, $value)) {
                    $problems[] = \sprintf('%s.%s: required.', $path, $required);
                }
            }
            foreach ($value as $name => $item) {
                $name = (string) $name;
                if (\is_array($properties[$name] ?? null)) {
                    array_push($problems, ...self::problems($properties[$name], $item, $path.'.'.$name));
                } elseif (false === ($schema['additionalProperties'] ?? true)) {
                    $problems[] = \sprintf('%s.%s: not an argument of this tool.', $path, $name);
                } elseif (\is_array($schema['additionalProperties'] ?? null)) {
                    array_push($problems, ...self::problems($schema['additionalProperties'], $item, $path.'.'.$name));
                }
            }
        }

        return $problems;
    }

    private static function isOfType(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => \is_array($value) && ([] === $value || !array_is_list($value)),
            'array' => \is_array($value) && array_is_list($value),
            'string' => \is_string($value),
            'integer' => \is_int($value),
            'number' => \is_int($value) || \is_float($value),
            'boolean' => \is_bool($value),
            'null' => null === $value,
            default => true,
        };
    }
}
