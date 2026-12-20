<?php

declare(strict_types=1);

namespace App\Module\Assistant\Infrastructure\Anthropic;

use Anthropic\Beta\Messages\BetaAssistantMessageParam;
use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaRawContentBlockDeltaEvent;
use Anthropic\Beta\Messages\BetaTextDelta;
use Anthropic\Beta\Messages\BetaTool;
use Anthropic\Beta\Messages\BetaUserMessageParam;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use App\Module\Assistant\Application\ChatModel;
use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;
use App\Module\Assistant\Domain\ApiJson;
use App\Module\Assistant\Domain\Block;
use App\Module\Assistant\Infrastructure\Model\AssistantDsn;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Claude API through Anthropic's PHP SDK (anthropic-ai/sdk): the Messages API, streamed,
 * with the server-side fallback should the model's safeguards refuse (the default routing, a
 * beta), the system prompt and the tools cached between the steps of a turn. Thinking is the
 * model's own (adaptive, always on for Claude Opus 5.5); its blocks are kept as the provider's
 * (Block::provider()) and sent back unchanged.
 */
#[Exclude]
final class AnthropicChat implements ChatModel
{
    private const string FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private ?Client $client = null;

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
        try {
            $stream = $this->client()->beta->messages->createStream(
                maxTokens: $this->maxTokens,
                // The SDK's own objects, read from the API's JSON as it reads its answers.
                messages: array_map(static fn (array $message): BetaUserMessageParam|BetaAssistantMessageParam => 'assistant' === $message['role']
                    ? BetaAssistantMessageParam::fromArray($message)
                    : BetaUserMessageParam::fromArray($message), self::messages($messages)),
                model: $this->dsn->model,
                // The last cacheable block: the tools and the system prompt, then the history, are
                // read again from the cache at each step.
                cacheControl: ['type' => 'ephemeral'],
                fallbacks: 'default',
                system: $system,
                tools: array_map(BetaTool::fromArray(...), $tools),
                betas: [self::FALLBACK_BETA],
            );
            $accumulator = MessageAccumulator::forBetaMessages();
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
                if ($event instanceof BetaRawContentBlockDeltaEvent && $event->delta instanceof BetaTextDelta) {
                    $onText($event->delta->text);
                }
            }
            if (!$accumulator->isComplete()) {
                throw new ModelFailed('The Claude API ended its answer early: try again.');
            }
            $message = $accumulator->message();
        } catch (APIStatusException $e) {
            $this->logger->warning('The Claude API refused the assistant\'s request: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            throw new ModelFailed(match ($e->getType()) {
                'rate_limit_error', 'overloaded_error' => 'The Claude API is busy: try again in a moment.', 'authentication_error', 'permission_error' => 'The Claude API refuses the installation\'s key.', default => 'The Claude API refused the request.',
            }, 0, $e);
        } catch (APIException $e) {
            $this->logger->warning('The Claude API could not be reached: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            throw new ModelFailed('The Claude API could not be reached: try again in a moment.', 0, $e);
        }
        if (!$message instanceof BetaMessage) {
            throw new ModelFailed('The Claude API answered no message.');
        }
        $usage = $message->usage;

        return new ModelReply(
            self::content(ApiJson::objects(ApiJson::decode(ApiJson::encode($message->content)))),
            self::stopReason((string) ($message->stopReason ?? 'end_turn')),
            $usage->inputTokens + ($usage->cacheCreationInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0) + $usage->outputTokens,
        );
    }

    /**
     * The conversation as the Messages API takes it: the assistant's blocks turned into the API's,
     * Claude's own sent back as they came, other providers' left out.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    public static function messages(array $messages): array
    {
        $wire = [];
        foreach (Block::forProvider($messages, AssistantDsn::ANTHROPIC) as $message) {
            $content = $message['content'];
            if (\is_array($content)) {
                $content = ApiJson::objects(array_map(static fn (array $block): array => match ($block['type'] ?? null) {
                    Block::TOOL_CALL => ['type' => 'tool_use', 'id' => Block::string($block, 'id'), 'name' => Block::string($block, 'name'), 'input' => $block['input'] ?? new \stdClass()],
                    Block::TOOL_RESULT => ['type' => 'tool_result', 'tool_use_id' => Block::string($block, 'call_id'), 'content' => Block::string($block, 'content'), 'is_error' => true === ($block['is_error'] ?? false)],
                    Block::PROVIDER => \is_array($block['data'] ?? null) ? $block['data'] : [],
                    default => ['type' => 'text', 'text' => Block::string($block, 'text')],
                }, $content));
            }
            $wire[] = ['role' => $message['role'], 'content' => $content];
        }

        return $wire;
    }

    /**
     * The API's blocks in the assistant's format: its text and tool calls, anything else (its
     * thinking) kept as Claude's own.
     *
     * @param list<array<string, mixed>> $blocks
     *
     * @return list<array<string, mixed>>
     */
    public static function content(array $blocks): array
    {
        return array_map(static fn (array $block): array => match ($block['type'] ?? null) {
            'text' => Block::text(Block::string($block, 'text')),
            'tool_use' => Block::toolCall(Block::string($block, 'id'), Block::string($block, 'name'), Block::input($block['input'] ?? null)),
            default => Block::provider(AssistantDsn::ANTHROPIC, $block),
        }, $blocks);
    }

    /**
     * @return ModelReply::*
     */
    private static function stopReason(string $reason): string
    {
        return match ($reason) {
            'tool_use' => ModelReply::TOOL_CALLS,
            'max_tokens', 'model_context_window_exceeded' => ModelReply::MAX_TOKENS,
            'refusal' => ModelReply::REFUSAL,
            default => ModelReply::END,
        };
    }

    private function client(): Client
    {
        if (null === $this->client) {
            // Idle at most two minutes between two pieces of the stream; ten minutes in all.
            $transport = new Psr18Client($this->http->withOptions(['timeout' => 120, 'max_duration' => 600]));
            $this->client = new Client(
                apiKey: $this->dsn->key,
                baseUrl: $this->dsn->baseUrl,
                requestOptions: ['transporter' => $transport, 'streamingTransporter' => $transport],
                openTelemetry: false,
            );
        }

        return $this->client;
    }
}
