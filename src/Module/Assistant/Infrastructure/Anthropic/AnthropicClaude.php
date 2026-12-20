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
use App\Module\Assistant\Application\ClaudeModel;
use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;
use App\Module\Assistant\Domain\ApiJson;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Claude API through Anthropic's PHP SDK (anthropic-ai/sdk): the Messages API, streamed,
 * with the server-side fallback should the model's safeguards refuse (the default routing, a
 * beta), the system prompt and the tools cached between the steps of a turn. Thinking is the
 * model's own (adaptive, always on for Claude Opus 5.5); its blocks come back with the content
 * and are sent back unchanged.
 */
#[AsAlias(ClaudeModel::class)]
final class AnthropicClaude implements ClaudeModel
{
    private const string FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private ?Client $client = null;

    public function __construct(
        #[Autowire('%app.assistant.api_key%')]
        #[\SensitiveParameter]
        private readonly string $apiKey,
        #[Autowire('%app.assistant.model%')]
        private readonly string $model,
        #[Autowire('%app.assistant.max_tokens%')]
        private readonly int $maxTokens,
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function configured(): bool
    {
        return '' !== trim($this->apiKey);
    }

    public function reply(string $system, array $tools, array $messages, callable $onText): ModelReply
    {
        if (!$this->configured()) {
            throw new ModelFailed('The assistant has no key to the Claude API: the installation sets ANTHROPIC_API_KEY.');
        }
        try {
            $stream = $this->client()->beta->messages->createStream(
                maxTokens: $this->maxTokens,
                // The SDK's own objects, read from the API's JSON as it reads its answers: sent
                // back as they came.
                messages: array_map(static fn (array $message): BetaUserMessageParam|BetaAssistantMessageParam => 'assistant' === ($message['role'] ?? null)
                    ? BetaAssistantMessageParam::fromArray($message)
                    : BetaUserMessageParam::fromArray($message), $messages),
                model: $this->model,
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
            ApiJson::objects(ApiJson::decode(ApiJson::encode($message->content))),
            (string) ($message->stopReason ?? 'end_turn'),
            $usage->inputTokens + ($usage->cacheCreationInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0) + $usage->outputTokens,
        );
    }

    private function client(): Client
    {
        if (null === $this->client) {
            // Idle at most two minutes between two pieces of the stream; ten minutes in all.
            $transport = new Psr18Client($this->http->withOptions(['timeout' => 120, 'max_duration' => 600]));
            $this->client = new Client(
                apiKey: $this->apiKey,
                requestOptions: ['transporter' => $transport, 'streamingTransporter' => $transport],
                openTelemetry: false,
            );
        }

        return $this->client;
    }
}
