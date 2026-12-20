<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Assistant;

use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;
use App\Module\Assistant\Domain\Block;
use App\Module\Assistant\Infrastructure\Model\AssistantDsn;
use App\Module\Assistant\Infrastructure\OpenAi\OpenAiChat;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenAiChatTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: list<string>, body: array<string, mixed>}> */
    private array $requests = [];

    public function testSendsTheConversationAsChatCompletions(): void
    {
        $chat = $this->chat('openai://sk-test@default?model=gpt-test', [self::stream(['choices' => [['delta' => ['content' => 'Fine.'], 'finish_reason' => 'stop']]])]);

        $chat->reply('Be brief.', [['name' => 'list_objects', 'description' => 'Lists', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]]], [
            ['role' => 'user', 'content' => 'Which projects?'],
            ['role' => 'assistant', 'content' => [
                Block::provider('anthropic', ['type' => 'thinking', 'signature' => 's']),
                Block::text('Let me look.'),
                Block::toolCall('call_1', 'list_objects', []),
                Block::toolCall('call_2', 'create_record', ['object' => 'project']),
            ]],
            ['role' => 'user', 'content' => [Block::toolResult('call_1', '{"objects":[]}', false), Block::toolResult('call_2', 'Declined.', true)]],
        ], static function (): void {});

        $request = $this->requests[0];
        self::assertSame(['POST', 'https://api.openai.com/v1/chat/completions'], [$request['method'], $request['url']]);
        self::assertContains('Authorization: Bearer sk-test', $request['headers']);
        $body = $request['body'];
        self::assertSame(['gpt-test', true, ['include_usage' => true], 16000], [$body['model'], $body['stream'], $body['stream_options'], $body['max_completion_tokens']]);
        self::assertArrayNotHasKey('max_tokens', $body);
        self::assertSame([['type' => 'function', 'function' => ['name' => 'list_objects', 'description' => 'Lists', 'parameters' => ['type' => 'object', 'properties' => []]]]], $body['tools']);
        self::assertSame([
            ['role' => 'system', 'content' => 'Be brief.'],
            ['role' => 'user', 'content' => 'Which projects?'],
            ['role' => 'assistant', 'content' => 'Let me look.', 'tool_calls' => [
                ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'list_objects', 'arguments' => '{}']],
                ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'create_record', 'arguments' => '{"object":"project"}']],
            ]],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"objects":[]}'],
            ['role' => 'tool', 'tool_call_id' => 'call_2', 'content' => 'Error: Declined.'],
        ], $body['messages']);
    }

    public function testAnotherServerWithoutKey(): void
    {
        $chat = $this->chat('openai://@localhost:11434/v1?model=llama&tls=0', [self::stream(['choices' => [['delta' => ['content' => 'Hi'], 'finish_reason' => 'stop']]])]);

        $chat->reply('S', [], [['role' => 'user', 'content' => 'Hello']], static function (): void {});

        $request = $this->requests[0];
        self::assertSame('http://localhost:11434/v1/chat/completions', $request['url']);
        self::assertSame([], array_values(array_filter($request['headers'], static fn (string $header): bool => str_starts_with(strtolower($header), 'authorization'))));
        self::assertSame(16000, $request['body']['max_tokens']);
        self::assertArrayNotHasKey('tools', $request['body']);
    }

    public function testReadsTheStreamedReply(): void
    {
        $chat = $this->chat('openai://k@default?model=m', [self::stream(
            ['choices' => [['delta' => ['role' => 'assistant', 'content' => 'I will '], 'finish_reason' => null]]],
            ['choices' => [['delta' => ['content' => 'look.'], 'finish_reason' => null]]],
            ['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'get_record', 'arguments' => '{"obj']]]]]]],
            ['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => 'ect":"project"}']]]]]]],
            ['choices' => [['delta' => ['tool_calls' => [['index' => 1, 'id' => 'call_b', 'function' => ['name' => 'list_objects', 'arguments' => '']]]]]]],
            ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150]],
        )]);
        $texts = [];

        $reply = $chat->reply('S', [], [['role' => 'user', 'content' => 'Hello']], static function (string $text) use (&$texts): void {
            $texts[] = $text;
        });

        self::assertSame(['I will ', 'look.'], $texts);
        self::assertEquals([
            Block::text('I will look.'),
            Block::toolCall('call_a', 'get_record', ['object' => 'project']),
            Block::toolCall('call_b', 'list_objects', []),
        ], $reply->content);
        self::assertSame([ModelReply::TOOL_CALLS, 150], [$reply->stopReason, $reply->tokens]);
    }

    public function testWhyItStopped(): void
    {
        $reply = fn (array ...$events): ModelReply => $this->chat('openai://k@default?model=m', [self::stream(...$events)])->reply('S', [], [['role' => 'user', 'content' => 'x']], static function (): void {});

        // Some servers end a reply calling tools with "stop".
        self::assertSame(ModelReply::TOOL_CALLS, $reply(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'c', 'function' => ['name' => 'list_objects', 'arguments' => '{}']]]], 'finish_reason' => 'stop']]])->stopReason);
        self::assertSame(ModelReply::MAX_TOKENS, $reply(['choices' => [['delta' => ['content' => 'Lo'], 'finish_reason' => 'length']]])->stopReason);
        self::assertSame(ModelReply::REFUSAL, $reply(['choices' => [['delta' => [], 'finish_reason' => 'content_filter']]])->stopReason);
        self::assertSame(ModelReply::REFUSAL, $reply(['choices' => [['delta' => ['refusal' => 'I cannot.'], 'finish_reason' => 'stop']]])->stopReason);
        self::assertSame(ModelReply::END, $reply(['choices' => [['delta' => ['content' => 'Done.'], 'finish_reason' => 'stop']]], ['choices' => [], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2]])->stopReason);
    }

    public function testFailuresAreTold(): void
    {
        $fails = function (MockResponse $response): string {
            try {
                $this->chat('openai://k@default?model=m', [$response])->reply('S', [], [['role' => 'user', 'content' => 'x']], static function (): void {});
            } catch (ModelFailed $e) {
                return $e->getMessage();
            }
            self::fail('No failure.');
        };

        self::assertStringContainsString('busy', $fails(new MockResponse('{"error":{"message":"slow down"}}', ['http_code' => 429])));
        self::assertStringContainsString('busy', $fails(new MockResponse('oops', ['http_code' => 503])));
        self::assertStringContainsString('refuses the installation\'s key', $fails(new MockResponse('{"error":{}}', ['http_code' => 401])));
        self::assertStringContainsString('check ASSISTANT_DSN', $fails(new MockResponse('{"error":{}}', ['http_code' => 404])));
        self::assertStringContainsString('refused the request', $fails(new MockResponse('{"error":{}}', ['http_code' => 400])));
        self::assertStringContainsString('could not be reached', $fails(new MockResponse([new TransportException('Connection refused')])));
        self::assertStringContainsString('ended its answer early', $fails(self::stream(['choices' => [['delta' => ['content' => 'Hal']]]])));
        self::assertStringContainsString('failed in its answer', $fails(self::stream(['error' => ['message' => 'overloaded']])));
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function chat(string $dsn, array $responses): OpenAiChat
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => AnthropicChatTest::headersOf($options['headers']), 'body' => AnthropicChatTest::bodyOf(\is_string($options['body']) ? $options['body'] : '{}')];

            return array_shift($responses) ?? throw new \LogicException('No more responses.');
        });

        return new OpenAiChat(AssistantDsn::parse($dsn), 16000, $http, new NullLogger());
    }

    /**
     * A streamed answer: each event a chunk of its own, then [DONE].
     *
     * @param array<mixed> ...$events
     */
    private static function stream(array ...$events): MockResponse
    {
        $chunks = array_map(static fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events);
        $chunks[] = "data: [DONE]\n\n";

        return new MockResponse($chunks, ['response_headers' => ['content-type' => 'text/event-stream']]);
    }
}
