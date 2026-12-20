<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Assistant;

use App\Module\Assistant\Infrastructure\Model\AssistantDsn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssistantDsnTest extends TestCase
{
    public function testTheProvidersOwnHost(): void
    {
        $dsn = AssistantDsn::parse('anthropic://sk-ant-key_1@default?model=claude-opus-5-5');

        self::assertSame(['anthropic', 'sk-ant-key_1', null, 'claude-opus-5-5'], [$dsn->provider, $dsn->key, $dsn->baseUrl, $dsn->model]);
        self::assertSame('claude-opus-5-5 (anthropic)', $dsn->describe());
        // Claude's model may be left out: the default one.
        self::assertSame('claude-opus-5-5', AssistantDsn::parse('anthropic://KEY@default')->model);
    }

    public function testAnotherServer(): void
    {
        $mistral = AssistantDsn::parse('openai://KEY@api.mistral.ai/v1?model=mistral-large');
        self::assertSame(['openai', 'https://api.mistral.ai/v1', 'mistral-large'], [$mistral->provider, $mistral->baseUrl, $mistral->model]);
        self::assertSame('mistral-large (openai, api.mistral.ai)', $mistral->describe());

        // A local one: over http, with no key.
        $ollama = AssistantDsn::parse('openai://@localhost:11434/v1/?model=llama3.1&tls=0');
        self::assertSame(['', 'http://localhost:11434/v1', 'llama3.1'], [$ollama->key, $ollama->baseUrl, $ollama->model]);

        // A key with characters a URL escapes.
        self::assertSame('a/b+c', AssistantDsn::parse('openai://a%2Fb%2Bc@default?model=m')->key);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notUnderstood(): iterable
    {
        yield 'not a DSN' => ['sk-ant-secret', 'is not a DSN'];
        yield 'an unknown provider' => ['gemini://sk-secret@default?model=x', 'names the provider "gemini"'];
        yield 'no model for openai' => ['openai://sk-secret@default', 'names no model'];
    }

    #[DataProvider('notUnderstood')]
    public function testWhyOneIsNotUnderstood(string $dsn, string $why): void
    {
        try {
            AssistantDsn::parse($dsn);
            self::fail('Understood.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($why, $e->getMessage());
            // Never the key.
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }
}
