<?php

declare(strict_types=1);

namespace App\Module\Assistant\Infrastructure\Model;

use App\Module\Assistant\Application\ChatModel;
use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;
use App\Module\Assistant\Infrastructure\Anthropic\AnthropicChat;
use App\Module\Assistant\Infrastructure\OpenAi\OpenAiChat;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The model ASSISTANT_DSN names, through the adapter of its provider's protocol: AnthropicChat
 * (the Claude API) or OpenAiChat (Chat Completions, which OpenAI and many others speak).
 */
#[AsAlias(ChatModel::class)]
final class ConfiguredChatModel implements ChatModel
{
    private ?ChatModel $model = null;

    private ?string $problem = null;

    public function __construct(
        #[Autowire('%app.assistant.dsn%')]
        #[\SensitiveParameter]
        private readonly string $dsn,
        #[Autowire('%app.assistant.max_tokens%')]
        private readonly int $maxTokens,
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function configured(): bool
    {
        return null !== $this->model();
    }

    public function describe(): string
    {
        return $this->model()?->describe() ?? (string) $this->problem;
    }

    public function name(): string
    {
        return $this->model()?->name() ?? '';
    }

    public function reply(string $system, array $tools, array $messages, callable $onText): ModelReply
    {
        $model = $this->model() ?? throw new ModelFailed('The assistant has no model: '.$this->problem);

        return $model->reply($system, $tools, $messages, $onText);
    }

    private function model(): ?ChatModel
    {
        if (null === $this->model && null === $this->problem) {
            if ('' === trim($this->dsn)) {
                $this->problem = 'the installation sets no ASSISTANT_DSN.';

                return null;
            }
            try {
                $dsn = AssistantDsn::parse($this->dsn);
            } catch (\InvalidArgumentException $e) {
                $this->problem = $e->getMessage();

                return null;
            }
            $this->model = AssistantDsn::ANTHROPIC === $dsn->provider
                ? new AnthropicChat($dsn, $this->maxTokens, $this->http, $this->logger)
                : new OpenAiChat($dsn, $this->maxTokens, $this->http, $this->logger);
        }

        return $this->model;
    }
}
