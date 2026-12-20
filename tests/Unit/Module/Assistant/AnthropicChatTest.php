<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Assistant;

use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;
use App\Module\Assistant\Domain\Block;
use App\Module\Assistant\Infrastructure\Anthropic\AnthropicChat;
use App\Module\Assistant\Infrastructure\Model\AssistantDsn;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AnthropicChatTest extends TestCase
{
    /** @var list<array{url: string, headers: list<string>, body: array<string, mixed>, raw: string}> */
    private array $requests = [];

    public function testAStreamedReplyInTheAssistantsFormat(): void
    {
        $chat = $this->chat('anthropic://sk-ant-test@default?model=claude-opus-5-5', [self::stream()]);
        $texts = [];

        $reply = $chat->reply('Be brief.', [['name' => 'get_record', 'description' => 'Reads', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]]], [
            ['role' => 'user', 'content' => 'Hello'],
        ], static function (string $text) use (&$texts): void {
            $texts[] = $text;
        });

        self::assertSame(['Hi'], $texts);
        self::assertEquals([
            Block::provider('anthropic', ['type' => 'thinking', 'signature' => 'SIG', 'thinking' => '']),
            Block::text('Hi'),
            Block::toolCall('toolu_1', 'get_record', ['object' => 'project']),
        ], $reply->content);
        // Every token: input, cache written and read, output.
        self::assertSame([ModelReply::TOOL_CALLS, 10 + 4 + 6 + 20], [$reply->stopReason, $reply->tokens]);

        $request = $this->requests[0];
        self::assertSame('https://api.anthropic.com/v1/messages', $request['url']);
        $headers = array_map(strtolower(...), $request['headers']);
        self::assertContains('anthropic-beta: server-side-fallback-2026-07-01', $headers);
        self::assertContains('authorization: bearer sk-ant-test', $headers);
        self::assertSame(['claude-opus-5-5', 16000, 'default', 'Be brief.', true], [$request['body']['model'], $request['body']['max_tokens'], $request['body']['fallbacks'], $request['body']['system'], $request['body']['stream']]);
        self::assertSame([['role' => 'user', 'content' => 'Hello']], $request['body']['messages']);
    }

    public function testSendsBackClaudesOwnBlocksOnly(): void
    {
        $chat = $this->chat('anthropic://k@default', [self::stream()]);

        $chat->reply('S', [], [
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => [
                Block::provider('anthropic', ['type' => 'thinking', 'thinking' => '', 'signature' => 'SIG']),
                Block::provider('other', ['type' => 'reasoning']),
                Block::text('Let me look.'),
                Block::toolCall('call_1', 'list_objects', []),
            ]],
            ['role' => 'user', 'content' => [Block::toolResult('call_1', 'No.', true)]],
        ], static function (): void {});

        // The SDK puts the members of a block in its own order: the same object.
        self::assertEquals([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'SIG'],
                ['type' => 'text', 'text' => 'Let me look.'],
                ['type' => 'tool_use', 'id' => 'call_1', 'name' => 'list_objects', 'input' => []],
            ]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'call_1', 'content' => 'No.', 'is_error' => true]]],
        ], $this->requests[0]['body']['messages']);
        // The empty input went as an object.
        self::assertStringContainsString('"input":{}', $this->requests[0]['raw']);
    }

    public function testAnotherHost(): void
    {
        $this->chat('anthropic://k@claude.example.com/proxy', [self::stream()])->reply('S', [], [['role' => 'user', 'content' => 'x']], static function (): void {});

        self::assertStringStartsWith('https://claude.example.com/proxy/v1/messages', $this->requests[0]['url']);
    }

    public function testAKeyRefused(): void
    {
        $chat = $this->chat('anthropic://bad@default', [new MockResponse('{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}', ['http_code' => 401, 'response_headers' => ['content-type' => 'application/json']])]);

        $this->expectException(ModelFailed::class);
        $this->expectExceptionMessage('The Claude API refuses the installation\'s key.');
        $chat->reply('S', [], [['role' => 'user', 'content' => 'x']], static function (): void {});
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function chat(string $dsn, array $responses): AnthropicChat
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $raw = '';
            if (\is_string($options['body'])) {
                $raw = $options['body'];
            } elseif ($options['body'] instanceof \Closure) {
                while (\is_string($piece = ($options['body'])(8192)) && '' !== $piece) {
                    $raw .= $piece;
                }
            }
            $this->requests[] = ['url' => $url, 'headers' => self::headersOf($options['headers']), 'body' => self::bodyOf($raw), 'raw' => $raw];

            return array_shift($responses) ?? throw new \LogicException('No more responses.');
        });

        return new AnthropicChat(AssistantDsn::parse($dsn), 16000, $http, new NullLogger());
    }

    private static function stream(): MockResponse
    {
        $events = [
            ['message_start', ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1, 'cache_creation_input_tokens' => 4, 'cache_read_input_tokens' => 6]]]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'SIG']]],
            ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Hi']]],
            ['content_block_stop', ['type' => 'content_block_stop', 'index' => 1]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_record', 'input' => new \stdClass()]]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"object": "project"}']]],
            ['content_block_stop', ['type' => 'content_block_stop', 'index' => 2]],
            ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 20]]],
            ['message_stop', ['type' => 'message_stop']],
        ];

        return new MockResponse(
            implode('', array_map(static fn (array $event): string => 'event: '.$event[0]."\ndata: ".json_encode($event[1])."\n\n", $events)),
            ['response_headers' => ['content-type' => 'text/event-stream']],
        );
    }

    /**
     * @return list<string>
     */
    public static function headersOf(mixed $headers): array
    {
        return array_values(array_filter(\is_array($headers) ? $headers : [], \is_string(...)));
    }

    /**
     * @return array<string, mixed>
     */
    public static function bodyOf(string $raw): array
    {
        $body = json_decode($raw, true);
        $members = [];
        foreach (\is_array($body) ? $body : [] as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }
}
