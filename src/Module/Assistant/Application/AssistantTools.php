<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

use App\Module\Assistant\Domain\Block;
use App\Shared\Mcp\McpArguments;
use App\Shared\Mcp\McpCallers;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Mcp\NotForAssistant;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The MCP server's tools (docs/mcp.md), offered to the assistant in the application and run in
 * the process, for the signed-in member (McpCallers::asAssistant()): the same checks, the same
 * permissions, the history naming the assistant.
 */
final class AssistantTools
{
    /** Declining a call answers it so: the model reads why it did not run. */
    public const string DECLINED = 'The person did not allow this call: it did not run.';

    /** The longest result handed to the model, in bytes: a longer one is cut. */
    private const int MAX_RESULT = 100_000;

    /** @var array<string, McpTool>|null by name */
    private ?array $tools = null;

    /**
     * @param iterable<McpTool> $all
     */
    public function __construct(
        #[AutowireIterator(McpTool::TAG)]
        private readonly iterable $all,
        private readonly McpCallers $callers,
        private readonly ChatModel $model,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The tools as the models take them, by name (a stable order, for the prompt's cache).
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach ($this->tools() as $tool) {
            $definitions[] = ['name' => $tool->name(), 'description' => $tool->description(), 'input_schema' => $tool->inputSchema()];
        }

        return $definitions;
    }

    public function find(string $name): ?McpTool
    {
        return $this->tools()[$name] ?? null;
    }

    /**
     * Whether the call runs without asking: a tool that only reads.
     */
    public function runsAlone(string $name): bool
    {
        return true === $this->find($name)?->readOnly();
    }

    public function title(string $name): string
    {
        return $this->find($name)?->title() ?? $name;
    }

    /**
     * Runs a tool_call block: its tool_result, an error the model can act on when it failed.
     *
     * @param array<string, mixed> $call
     *
     * @return array{type: 'tool_result', call_id: string, content: string, is_error: bool}
     */
    public function run(array $call, string $conversation): array
    {
        $id = \is_string($call['id'] ?? null) ? $call['id'] : '';
        $name = \is_string($call['name'] ?? null) ? $call['name'] : '';
        $tool = $this->find($name);
        if (null === $tool) {
            return self::result($id, \sprintf('No tool "%s".', $name), true);
        }
        $arguments = self::arguments($call['input'] ?? null);
        $problems = McpArguments::problems($tool->inputSchema(), $arguments);
        if ([] !== $problems) {
            return self::result($id, 'The arguments are not valid: '.implode(' ', $problems), true);
        }
        try {
            $result = $this->callers->asAssistant($conversation, $this->model->name(), static fn (): array => $tool->call($arguments));
        } catch (McpToolFailed $e) {
            return self::result($id, $e->getMessage(), true);
        } catch (\Throwable $e) {
            $this->logger->error('The assistant\'s call of {tool} failed: {message}', ['tool' => $name, 'message' => $e->getMessage(), 'exception' => $e]);

            return self::result($id, 'The tool failed unexpectedly.', true);
        }
        $text = json_encode($result, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        if (\strlen($text) > self::MAX_RESULT) {
            $text = mb_strcut($text, 0, self::MAX_RESULT).' [cut: the result was too long; ask for less, a page at a time]';
        }

        return self::result($id, $text, false);
    }

    /**
     * The answer to a call the member declined.
     *
     * @param array<string, mixed> $call
     *
     * @return array{type: 'tool_result', call_id: string, content: string, is_error: bool}
     */
    public static function declined(array $call): array
    {
        return self::result(\is_string($call['id'] ?? null) ? $call['id'] : '', self::DECLINED, true);
    }

    /**
     * @return array{type: 'tool_result', call_id: string, content: string, is_error: bool}
     */
    public static function result(string $id, string $content, bool $error): array
    {
        return Block::toolResult($id, $content, $error);
    }

    /**
     * The arguments as the tools take them: an object read into an array, its own members as
     * arrays too.
     *
     * @return array<string, mixed>
     */
    public static function arguments(mixed $input): array
    {
        $plain = json_decode(json_encode($input, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        $arguments = [];
        foreach (\is_array($plain) ? $plain : [] as $name => $value) {
            $arguments[(string) $name] = $value;
        }

        return $arguments;
    }

    /**
     * @return array<string, McpTool>
     */
    private function tools(): array
    {
        if (null === $this->tools) {
            $tools = [];
            foreach ($this->all as $tool) {
                if (!$tool instanceof NotForAssistant) {
                    $tools[$tool->name()] = $tool;
                }
            }
            ksort($tools);
            $this->tools = $tools;
        }

        return $this->tools;
    }
}
