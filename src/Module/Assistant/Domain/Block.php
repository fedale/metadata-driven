<?php

declare(strict_types=1);

namespace App\Module\Assistant\Domain;

/**
 * The blocks of a message of a conversation, in the assistant's own format, the same whatever
 * the model (docs/internal/assistant-providers-plan.md): each adapter turns them into its API's
 * and back.
 *
 * - text {text};
 * - tool_call {id, name, input}: the model calls a tool, its input an object;
 * - tool_result {call_id, content, is_error}: what the call gave, or why it failed or did not run;
 * - provider {provider, data}: a block only that provider reads (Claude's thinking, with its
 *   signature), sent back to it as it came and left out for any other.
 */
final class Block
{
    public const string TEXT = 'text';
    public const string TOOL_CALL = 'tool_call';
    public const string TOOL_RESULT = 'tool_result';
    public const string PROVIDER = 'provider';

    /**
     * @return array{type: 'text', text: string}
     */
    public static function text(string $text): array
    {
        return ['type' => self::TEXT, 'text' => $text];
    }

    /**
     * @param array<string, mixed>|\stdClass $input an empty object stays one
     *
     * @return array{type: 'tool_call', id: string, name: string, input: array<string, mixed>|\stdClass}
     */
    public static function toolCall(string $id, string $name, array|\stdClass $input): array
    {
        return ['type' => self::TOOL_CALL, 'id' => $id, 'name' => $name, 'input' => [] === $input ? new \stdClass() : $input];
    }

    /**
     * @return array{type: 'tool_result', call_id: string, content: string, is_error: bool}
     */
    public static function toolResult(string $callId, string $content, bool $error): array
    {
        return ['type' => self::TOOL_RESULT, 'call_id' => $callId, 'content' => $content, 'is_error' => $error];
    }

    /**
     * @param array<string, mixed> $data the block as that provider's API gave it
     *
     * @return array{type: 'provider', provider: string, data: array<string, mixed>}
     */
    public static function provider(string $provider, array $data): array
    {
        return ['type' => self::PROVIDER, 'provider' => $provider, 'data' => $data];
    }

    /**
     * A call's input as the format keeps it: an object, members by name, an empty one as such
     * (anything else, which no tool takes, becomes an empty one).
     *
     * @return array<string, mixed>|\stdClass
     */
    public static function input(mixed $input): array|\stdClass
    {
        if ($input instanceof \stdClass) {
            return $input;
        }
        if (!\is_array($input) || [] === $input || array_is_list($input)) {
            return new \stdClass();
        }
        $members = [];
        foreach ($input as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }

    /**
     * @param array<string, mixed> $block
     */
    public static function string(array $block, string $member): string
    {
        return \is_string($block[$member] ?? null) ? $block[$member] : '';
    }

    /**
     * The messages as one provider is to read them: the blocks of others left out, a message left
     * empty skipped, two of the same role in a row merged (a provider's API wants them to
     * alternate). A message's content stays a string when it was one and is not merged.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    public static function forProvider(array $messages, string $provider): array
    {
        $kept = [];
        foreach ($messages as $message) {
            $role = 'assistant' === ($message['role'] ?? null) ? 'assistant' : 'user';
            $content = $message['content'] ?? null;
            if (\is_string($content)) {
                if ('' === $content) {
                    continue;
                }
            } else {
                $content = array_values(array_filter(
                    ApiJson::objects($content),
                    static fn (array $block): bool => self::PROVIDER !== ($block['type'] ?? null) || $provider === ($block['provider'] ?? null),
                ));
                if ([] === $content) {
                    continue;
                }
            }
            $last = array_key_last($kept);
            if (null !== $last && $kept[$last]['role'] === $role) {
                $kept[$last]['content'] = [...self::blocks($kept[$last]['content']), ...self::blocks($content)];
                continue;
            }
            $kept[] = ['role' => $role, 'content' => $content];
        }

        return $kept;
    }

    /**
     * @param string|list<array<string, mixed>> $content
     *
     * @return list<array<string, mixed>>
     */
    public static function blocks(string|array $content): array
    {
        return \is_string($content) ? [self::text($content)] : $content;
    }
}
