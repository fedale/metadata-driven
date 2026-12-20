<?php

declare(strict_types=1);

namespace App\Module\Assistant\Infrastructure\OpenAi;

use App\Module\Assistant\Application\ChatModel;
use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;
use App\Module\Assistant\Domain\ApiJson;
use App\Module\Assistant\Domain\Block;
use App\Module\Assistant\Infrastructure\Model\AssistantDsn;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The Chat Completions protocol, streamed, over Symfony's HttpClient: OpenAI's, and that of the
 * servers speaking it (Mistral, Groq, OpenRouter, Ollama, vLLM, LM Studio and others). A request
 * is never sent again by itself: a retry would be billed twice. A tool's error is told in its
 * result's text, the protocol having no flag for it.
 */
#[Exclude]
final class OpenAiChat implements ChatModel
{
    private const string OPENAI = 'https://api.openai.com/v1';

    public function __construct(
        private readonly AssistantDsn $dsn,
        private readonly int $maxTokens,
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function configured(): bool
    {
        return true;
    }

    public function describe(): string
    {
        return $this->dsn->describe();
    }

    public function name(): string
    {
        return $this->dsn->model;
    }

    public function reply(string $system, array $tools, array $messages, callable $onText): ModelReply
    {
        $body = [
            'model' => $this->dsn->model,
            'messages' => [['role' => 'system', 'content' => $system], ...self::messages($messages)],
            'stream' => true,
            'stream_options' => ['include_usage' => true],
            // OpenAI's own API wants the newer name; the servers speaking its protocol, the older.
            null === $this->dsn->baseUrl ? 'max_completion_tokens' : 'max_tokens' => $this->maxTokens,
        ];
        if ([] !== $tools) {
            $body['tools'] = array_map(static fn (array $tool): array => ['type' => 'function', 'function' => [
                'name' => $tool['name'] ?? '',
                'description' => $tool['description'] ?? '',
                'parameters' => $tool['input_schema'] ?? new \stdClass(),
            ]], $tools);
        }
        $headers = ['Accept' => 'text/event-stream'];
        if ('' !== $this->dsn->key) {
            $headers['Authorization'] = 'Bearer '.$this->dsn->key;
        }

        try {
            $response = $this->http->request('POST', ($this->dsn->baseUrl ?? self::OPENAI).'/chat/completions', [
                'headers' => $headers,
                'body' => ApiJson::encode($body),
                'buffer' => false,
                // Idle at most two minutes between two pieces of the stream; ten minutes in all.
                'timeout' => 120,
                'max_duration' => 600,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw $this->refused($status, $response);
            }

            return $this->read($response, $onText);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('The assistant\'s model could not be reached: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            throw new ModelFailed('The assistant\'s model could not be reached: try again in a moment.', 0, $e);
        }
    }

    /**
     * The conversation as Chat Completions takes it: the assistant's text and calls in one
     * message, each result a message of the role tool; other providers' blocks left out.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array<string, mixed>>
     */
    public static function messages(array $messages): array
    {
        $wire = [];
        foreach (Block::forProvider($messages, AssistantDsn::OPENAI) as $message) {
            if (\is_string($message['content'])) {
                $wire[] = ['role' => $message['role'], 'content' => $message['content']];
                continue;
            }
            if ('assistant' === $message['role']) {
                $texts = [];
                $calls = [];
                foreach ($message['content'] as $block) {
                    if (Block::TEXT === ($block['type'] ?? null)) {
                        $texts[] = Block::string($block, 'text');
                    } elseif (Block::TOOL_CALL === ($block['type'] ?? null)) {
                        $calls[] = ['id' => Block::string($block, 'id'), 'type' => 'function', 'function' => [
                            'name' => Block::string($block, 'name'),
                            'arguments' => ApiJson::encode($block['input'] ?? new \stdClass()),
                        ]];
                    }
                }
                $text = implode("\n\n", array_filter($texts, static fn (string $text): bool => '' !== $text));
                if ('' === $text && [] === $calls) {
                    continue;
                }
                $assistant = ['role' => 'assistant', 'content' => '' === $text ? null : $text];
                if ([] !== $calls) {
                    $assistant['tool_calls'] = $calls;
                }
                $wire[] = $assistant;
                continue;
            }
            foreach ($message['content'] as $block) {
                if (Block::TOOL_RESULT === ($block['type'] ?? null)) {
                    $content = Block::string($block, 'content');
                    $wire[] = ['role' => 'tool', 'tool_call_id' => Block::string($block, 'call_id'), 'content' => true === ($block['is_error'] ?? false) ? 'Error: '.$content : $content];
                } elseif (Block::TEXT === ($block['type'] ?? null)) {
                    $wire[] = ['role' => 'user', 'content' => Block::string($block, 'text')];
                }
            }
        }

        return $wire;
    }

    /**
     * The streamed answer: its text given as it comes, its calls put together from their pieces.
     *
     * @param callable(string): void $onText
     */
    private function read(ResponseInterface $response, callable $onText): ModelReply
    {
        $buffer = '';
        $text = '';
        $refusal = '';
        /** @var array<int, array{id: string, name: string, arguments: string}> $calls */
        $calls = [];
        $finish = null;
        $tokens = 0;
        foreach ($this->http->stream($response) as $chunk) {
            $buffer .= $chunk->getContent();
            while (false !== $end = strpos($buffer, "\n")) {
                $line = rtrim(substr($buffer, 0, $end), "\r");
                $buffer = substr($buffer, $end + 1);
                if (!str_starts_with($line, 'data:')) {
                    continue;
                }
                $data = trim(substr($line, 5));
                if ('[DONE]' === $data) {
                    break 2;
                }
                $event = json_decode($data, true);
                if (!\is_array($event)) {
                    continue;
                }
                if (\is_array($event['error'] ?? null)) {
                    $this->logger->warning('The assistant\'s model failed in its answer: {message}', ['message' => $data]);

                    throw new ModelFailed('The assistant\'s model failed in its answer: try again.');
                }
                if (\is_array($event['usage'] ?? null)) {
                    $usage = $event['usage'];
                    $tokens = \is_int($usage['total_tokens'] ?? null)
                        ? $usage['total_tokens']
                        : (\is_int($usage['prompt_tokens'] ?? null) ? $usage['prompt_tokens'] : 0) + (\is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : 0);
                }
                $choices = \is_array($event['choices'] ?? null) ? $event['choices'] : [];
                $choice = \is_array($choices[0] ?? null) ? $choices[0] : [];
                $delta = \is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
                if (\is_string($delta['content'] ?? null) && '' !== $delta['content']) {
                    $text .= $delta['content'];
                    $onText($delta['content']);
                }
                if (\is_string($delta['refusal'] ?? null)) {
                    $refusal .= $delta['refusal'];
                }
                foreach (\is_array($delta['tool_calls'] ?? null) ? $delta['tool_calls'] : [] as $piece) {
                    if (!\is_array($piece)) {
                        continue;
                    }
                    $index = \is_int($piece['index'] ?? null) ? $piece['index'] : \count($calls);
                    $call = $calls[$index] ?? ['id' => '', 'name' => '', 'arguments' => ''];
                    $function = \is_array($piece['function'] ?? null) ? $piece['function'] : [];
                    if (\is_string($piece['id'] ?? null) && '' !== $piece['id']) {
                        $call['id'] = $piece['id'];
                    }
                    if (\is_string($function['name'] ?? null)) {
                        $call['name'] .= $function['name'];
                    }
                    if (\is_string($function['arguments'] ?? null)) {
                        $call['arguments'] .= $function['arguments'];
                    }
                    $calls[$index] = $call;
                }
                if (\is_string($choice['finish_reason'] ?? null)) {
                    $finish = $choice['finish_reason'];
                }
            }
        }
        if (null === $finish && '' === $refusal) {
            throw new ModelFailed('The assistant\'s model ended its answer early: try again.');
        }

        $content = '' === $text ? [] : [Block::text($text)];
        ksort($calls);
        foreach ($calls as $index => $call) {
            $content[] = Block::toolCall('' === $call['id'] ? 'call_'.$index : $call['id'], $call['name'], $this->input($call['arguments']));
        }

        return new ModelReply($content, match (true) {
            '' !== $refusal, 'content_filter' === $finish => ModelReply::REFUSAL,
            'length' === $finish => ModelReply::MAX_TOKENS,
            // Some servers end a reply calling tools with "stop".
            [] !== $calls => ModelReply::TOOL_CALLS,
            default => ModelReply::END,
        }, $tokens);
    }

    /**
     * A call's arguments, JSON as the model wrote them: an object, an empty one when they are not
     * (the tool then says what it misses).
     *
     * @return array<string, mixed>|\stdClass
     */
    private function input(string $arguments): array|\stdClass
    {
        if ('' === trim($arguments)) {
            return new \stdClass();
        }
        try {
            $input = ApiJson::decode($arguments);
        } catch (\JsonException) {
            $this->logger->notice('The assistant\'s model wrote arguments that are not JSON: {arguments}', ['arguments' => mb_strcut($arguments, 0, 500)]);

            return new \stdClass();
        }

        return Block::input($input);
    }

    private function refused(int $status, ResponseInterface $response): ModelFailed
    {
        $body = $response->getContent(false);
        $this->logger->warning('The assistant\'s model refused the request ({status}): {message}', ['status' => $status, 'message' => mb_strcut($body, 0, 2000)]);

        return new ModelFailed(match (true) {
            429 === $status, $status >= 500 => 'The assistant\'s model is busy: try again in a moment.',
            401 === $status, 403 === $status => 'The assistant\'s model refuses the installation\'s key.',
            404 === $status => 'The assistant\'s model was not found: check ASSISTANT_DSN (its address and model).',
            default => 'The assistant\'s model refused the request.',
        });
    }
}
