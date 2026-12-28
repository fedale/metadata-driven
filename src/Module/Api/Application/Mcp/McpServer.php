<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Mcp;

use App\Shared\AppVersion;
use App\Shared\Mcp\McpArguments;
use App\Shared\Mcp\McpPrompt;
use App\Shared\Mcp\McpResources;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The workspace's MCP server (docs/mcp.md, phase 1 of docs/internal/mcp-plan.md): JSON-RPC 2.0
 * over Streamable HTTP, one POST and one JSON answer, no session, no stream.
 *
 * Two eras of the protocol on the one address, as the 2026-07-28 revision allows:
 * - 2026-07-28: no handshake; each request names its revision and the client's capabilities in
 *   its _meta, the headers MCP-Protocol-Version, Mcp-Method and Mcp-Name repeat the body;
 *   server/discover; every result says its resultType, the lists and reads how long they keep.
 * - 2025-11-25, 2025-06-18, 2025-03-26: initialize, its notification, ping; no session id is
 *   given (each request stands alone, the server keeps nothing); MCP-Protocol-Version on the
 *   requests after initialize, 2025-03-26 assumed without it.
 *
 * Tools, resources and prompts are the modules' (McpTool, McpResources, McpPrompt), run as the
 * caller.
 */
final readonly class McpServer
{
    public const string MODERN = '2026-07-28';

    /** The revisions with initialize, newest first. */
    public const array LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private const string META_VERSION = 'io.modelcontextprotocol/protocolVersion';
    private const string META_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
    private const string META_SERVER = 'io.modelcontextprotocol/serverInfo';

    /** Those that name what they act on, in Mcp-Name (2026-07-28). */
    private const array NAMED = ['tools/call' => 'name', 'resources/read' => 'uri', 'prompts/get' => 'name'];

    /** @var array<string, McpTool> by name */
    private array $tools;

    /** @var array<string, McpPrompt> by name */
    private array $prompts;

    /**
     * @param iterable<McpTool>      $tools
     * @param iterable<McpResources> $resources
     * @param iterable<McpPrompt>    $prompts
     */
    public function __construct(
        #[AutowireIterator(McpTool::TAG)]
        iterable $tools,
        #[AutowireIterator(McpResources::TAG)]
        private iterable $resources,
        private CurrentWorkspace $workspace,
        private Workspaces $workspaces,
        private LoggerInterface $logger,
        private AppVersion $version,
        #[AutowireIterator(McpPrompt::TAG)]
        iterable $prompts = [],
    ) {
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name()] = $tool;
        }
        ksort($byName);
        $this->tools = $byName;
        $byName = [];
        foreach ($prompts as $prompt) {
            $byName[$prompt->name()] = $prompt;
        }
        ksort($byName);
        $this->prompts = $byName;
    }

    public function handle(Request $request): Response
    {
        $origin = $request->headers->get('Origin');
        if (null !== $origin && $origin !== $request->getSchemeAndHttpHost()) {
            return self::error(null, new McpError(McpError::INVALID_REQUEST, 'This Origin may not call the server.', Response::HTTP_FORBIDDEN));
        }
        try {
            $message = json_decode($request->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::error(null, new McpError(McpError::PARSE_ERROR, 'The body is not JSON.', Response::HTTP_BAD_REQUEST));
        }
        if (!\is_array($message) || array_is_list($message) || '2.0' !== ($message['jsonrpc'] ?? null) || !\is_string($message['method'] ?? null)) {
            // A batch too: the transport takes one message a request.
            return self::error(null, new McpError(McpError::INVALID_REQUEST, 'One JSON-RPC 2.0 request or notification a POST.', Response::HTTP_BAD_REQUEST));
        }
        $id = $message['id'] ?? null;
        if (!\array_key_exists('id', $message)) {
            // A notification (initialized, cancelled): nothing to answer.
            return new Response(null, Response::HTTP_ACCEPTED);
        }
        if (!\is_string($id) && !\is_int($id)) {
            return self::error(null, new McpError(McpError::INVALID_REQUEST, 'The id is a string or a number.', Response::HTTP_BAD_REQUEST));
        }
        $method = $message['method'];
        $params = \is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            $modern = $this->era($request, $method, $params);
            $result = $this->dispatch($method, $params, $modern);
        } catch (McpError $e) {
            return self::error($id, $e);
        } catch (\Throwable $e) {
            $this->logger->error('MCP request failed: {message}', ['message' => $e->getMessage(), 'exception' => $e, 'method' => $method]);

            return self::error($id, new McpError(McpError::INTERNAL_ERROR, 'The server failed to answer.'));
        }
        if ($modern) {
            $result = ['resultType' => 'complete'] + $result;
            $result['_meta'] = [self::META_SERVER => $this->serverInfo()];
        }

        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    /**
     * Whether the request is of 2026-07-28 (its _meta) or of a revision with initialize; its
     * headers checked.
     *
     * @param array<mixed> $params
     *
     * @throws McpError
     */
    private function era(Request $request, string $method, array $params): bool
    {
        $header = $request->headers->get('MCP-Protocol-Version');
        $meta = \is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $version = $meta[self::META_VERSION] ?? null;
        if (null === $version && 'initialize' !== $method && self::MODERN !== $header) {
            if (null !== $header && !\in_array($header, self::LEGACY, true)) {
                throw self::unsupported($header, Response::HTTP_BAD_REQUEST);
            }

            return false;
        }
        if ('initialize' === $method && null === $version) {
            return false;
        }
        if (!\is_string($version) || !\is_array($meta[self::META_CAPABILITIES] ?? null)) {
            throw new McpError(McpError::INVALID_PARAMS, \sprintf('_meta must name the protocol version (%s) and the client capabilities (%s).', self::META_VERSION, self::META_CAPABILITIES), Response::HTTP_BAD_REQUEST);
        }
        if (self::MODERN !== $version) {
            throw self::unsupported($version, Response::HTTP_BAD_REQUEST, McpError::UNSUPPORTED_PROTOCOL_VERSION);
        }
        if ($header !== $version) {
            throw self::mismatch('MCP-Protocol-Version');
        }
        if ($request->headers->get('Mcp-Method') !== $method) {
            throw self::mismatch('Mcp-Method');
        }
        if (isset(self::NAMED[$method]) && $request->headers->get('Mcp-Name') !== ($params[self::NAMED[$method]] ?? null)) {
            throw self::mismatch('Mcp-Name');
        }

        return true;
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     *
     * @throws McpError
     */
    private function dispatch(string $method, array $params, bool $modern): array
    {
        return match ($method) {
            'initialize' => $this->initialize($params),
            'ping' => [],
            'server/discover' => $modern ? $this->discover() : throw self::unknownMethod($method, false),
            'tools/list' => ['tools' => array_values(array_map(self::describeTool(...), $this->tools))] + self::cache($modern, 300000, 'public'),
            'tools/call' => $this->callTool($params),
            'resources/list' => ['resources' => $this->listResources()] + self::cache($modern, 60000, 'private'),
            'resources/templates/list' => ['resourceTemplates' => $this->resourceTemplates()] + self::cache($modern, 300000, 'public'),
            'resources/read' => $this->readResource($params) + self::cache($modern, 60000, 'private'),
            'prompts/list' => ['prompts' => array_values(array_map(self::describePrompt(...), $this->prompts))] + self::cache($modern, 600000, 'public'),
            'prompts/get' => $this->getPrompt($params),
            default => throw self::unknownMethod($method, $modern),
        };
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            // The one asked for when spoken here, else the newest with initialize.
            'protocolVersion' => \is_string($requested) && \in_array($requested, self::LEGACY, true) ? $requested : self::LEGACY[0],
            'capabilities' => self::capabilities(),
            'serverInfo' => $this->serverInfo(),
            'instructions' => $this->instructions(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        return [
            'supportedVersions' => [self::MODERN, ...self::LEGACY],
            'capabilities' => self::capabilities(),
            'instructions' => $this->instructions(),
            'ttlMs' => 3600000,
            'cacheScope' => 'private',
        ];
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     *
     * @throws McpError
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $tool = \is_string($name) ? ($this->tools[$name] ?? null) : null;
        if (null === $tool) {
            throw new McpError(McpError::INVALID_PARAMS, \sprintf('Unknown tool: %s', \is_string($name) ? $name : '(none)'));
        }
        $arguments = $params['arguments'] ?? [];
        $problems = McpArguments::problems($tool->inputSchema(), $arguments);
        if ([] !== $problems || !\is_array($arguments)) {
            return self::toolError('The arguments are not valid: '.implode(' ', $problems));
        }
        try {
            /** @var array<string, mixed> $arguments */
            $data = $tool->call($arguments);
        } catch (McpToolFailed $e) {
            return self::toolError($e->getMessage());
        }

        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)]],
            'structuredContent' => $data,
            'isError' => false,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listResources(): array
    {
        $list = [];
        foreach ($this->resources as $provider) {
            array_push($list, ...$provider->list());
        }

        return $list;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resourceTemplates(): array
    {
        $list = [];
        foreach ($this->resources as $provider) {
            array_push($list, ...$provider->templates());
        }

        return $list;
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     *
     * @throws McpError
     */
    private function readResource(array $params): array
    {
        $uri = $params['uri'] ?? null;
        if (!\is_string($uri)) {
            throw new McpError(McpError::INVALID_PARAMS, 'resources/read takes a uri.');
        }
        foreach ($this->resources as $provider) {
            try {
                $content = $provider->read($uri);
            } catch (McpToolFailed $e) {
                throw new McpError(McpError::INVALID_PARAMS, $e->getMessage(), data: ['uri' => $uri]);
            }
            if (null !== $content) {
                return ['contents' => [['uri' => $uri] + $content]];
            }
        }

        throw new McpError(McpError::INVALID_PARAMS, 'Resource not found', data: ['uri' => $uri]);
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     *
     * @throws McpError
     */
    private function getPrompt(array $params): array
    {
        $name = $params['name'] ?? null;
        $prompt = \is_string($name) ? ($this->prompts[$name] ?? null) : null;
        if (null === $prompt) {
            throw new McpError(McpError::INVALID_PARAMS, \sprintf('Unknown prompt: %s', \is_string($name) ? $name : '(none)'));
        }
        $given = \is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $arguments = [];
        foreach ($prompt->arguments() as $argument) {
            $value = $given[$argument['name']] ?? null;
            if (!\is_string($value) || '' === trim($value)) {
                if ($argument['required']) {
                    throw new McpError(McpError::INVALID_PARAMS, \sprintf('The prompt %s needs the argument %s.', $prompt->name(), $argument['name']));
                }
                continue;
            }
            $arguments[$argument['name']] = $value;
        }

        return [
            'description' => $prompt->description(),
            'messages' => array_map(static fn (array $message): array => ['role' => $message['role'], 'content' => ['type' => 'text', 'text' => $message['text']]], $prompt->messages($arguments)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function describePrompt(McpPrompt $prompt): array
    {
        return ['name' => $prompt->name(), 'title' => $prompt->title(), 'description' => $prompt->description(), 'arguments' => $prompt->arguments()];
    }

    /**
     * @return array<string, mixed>
     */
    private static function describeTool(McpTool $tool): array
    {
        return [
            'name' => $tool->name(),
            'title' => $tool->title(),
            'description' => $tool->description(),
            'inputSchema' => $tool->inputSchema(),
            'annotations' => [
                'title' => $tool->title(),
                'readOnlyHint' => $tool->readOnly(),
                'destructiveHint' => !$tool->readOnly() && $tool->destructive(),
                'idempotentHint' => $tool->readOnly(),
                // The workspace only: nothing outside it.
                'openWorldHint' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function capabilities(): array
    {
        return ['tools' => (object) [], 'resources' => (object) [], 'prompts' => (object) []];
    }

    /**
     * @return array{name: string, title: string, version: string}
     */
    private function serverInfo(): array
    {
        return ['name' => 'metadata-driven', 'title' => $this->workspaceName(), 'version' => $this->version->number];
    }

    private function instructions(): string
    {
        return \sprintf(
            'The workspace "%s" of metadata-driven, a platform whose data model (objects, their fields, relations and statuses) is defined by its users. '
            .'Every call acts as the person (or the API key) connected, with their rights: an object or a field they may not read is not there. '
            .'Start with list_objects, then describe_object for the fields of an object, before search_records, get_record and record_history; for a count, a sum or a figure by group, aggregate_records; for the figures the workspace follows, list_dashboards and read_dashboard. '
            .'Records are written with create_record, update_record, transition_record and delete_record, and the manual workflows of an object (list_workflows) run with run_workflow; '
            .'every write is kept in the record\'s history. Confirm a delete, or a workflow\'s run, with the person first. '
            .'The messages between members are there only for a connection the person gave them to: list_conversations, read_conversation, and send_message, which writes in their name: ask them first. '
            .'To build or extend the application itself (objects, fields, statuses, roles), read describe_platform and follow the design_app prompt: the model is written as a draft package (write_draft, validate_draft, preview_draft) and installed with install_draft once the person agrees; its next version starts from export_draft, and goes through preview_upgrade and upgrade_draft. '
            .'A small change to the model in place (an object, a field, a form, a view, a dashboard, a block of the pages, the navigation, a role\'s record permissions) has its own tool: create_object, add_field, update_field, save_view, save_dashboard, save_block, change_navigation, save_role and the others; confirm it with the person first.',
            $this->workspaceName(),
        );
    }

    private function workspaceName(): string
    {
        return $this->workspaces->byId($this->workspace->id())->name ?? 'metadata-driven';
    }

    /**
     * The caching hints of 2026-07-28's lists and reads; nothing before it.
     *
     * @return array<string, mixed>
     */
    private static function cache(bool $modern, int $ttlMs, string $scope): array
    {
        return $modern ? ['ttlMs' => $ttlMs, 'cacheScope' => $scope] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolError(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    private static function unsupported(string $requested, int $status, int $code = McpError::INVALID_PARAMS): McpError
    {
        return new McpError($code, 'Unsupported protocol version', $status, ['supported' => [self::MODERN, ...self::LEGACY], 'requested' => $requested]);
    }

    private static function mismatch(string $header): McpError
    {
        return new McpError(McpError::HEADER_MISMATCH, \sprintf('The header %s is missing, or doesn\'t say what the body says.', $header), Response::HTTP_BAD_REQUEST);
    }

    private static function unknownMethod(string $method, bool $modern): McpError
    {
        return new McpError(McpError::METHOD_NOT_FOUND, \sprintf('Method not found: %s', $method), $modern ? Response::HTTP_NOT_FOUND : Response::HTTP_OK);
    }

    private static function error(string|int|null $id, McpError $e): JsonResponse
    {
        $error = ['code' => $e->rpcCode, 'message' => $e->getMessage()];
        if (null !== $e->data) {
            $error['data'] = $e->data;
        }

        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], $e->status);
    }
}
