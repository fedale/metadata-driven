<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Api\OAuth;

use App\Module\Api\Infrastructure\OAuth\ClientMetadataDocuments;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ClientMetadataDocumentsTest extends TestCase
{
    private const string CLIENT_ID = 'https://assistant.example/oauth/client.json';

    public function testADocument(): void
    {
        $documents = self::documents(['client_id' => self::CLIENT_ID, 'client_name' => ' Assistant ', 'redirect_uris' => ['https://assistant.example/cb']]);
        self::assertSame(['name' => 'Assistant', 'redirect_uris' => ['https://assistant.example/cb']], $documents->read(self::CLIENT_ID));
    }

    public function testNamedByItsHostWithoutAName(): void
    {
        $documents = self::documents(['client_id' => self::CLIENT_ID, 'redirect_uris' => ['https://assistant.example/cb']]);
        self::assertSame('assistant.example', $documents->read(self::CLIENT_ID)['name'] ?? null);
    }

    public function testAClientThatCanAlsoBePublic(): void
    {
        // As ChatGPT's document: private_key_jwt declared, `none` among the methods it supports.
        $documents = self::documents([
            'client_id' => self::CLIENT_ID,
            'client_name' => 'ChatGPT',
            'redirect_uris' => ['https://assistant.example/cb'],
            'token_endpoint_auth_method' => 'private_key_jwt',
            'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
        ]);
        self::assertSame(['name' => 'ChatGPT', 'redirect_uris' => ['https://assistant.example/cb']], $documents->read(self::CLIENT_ID));
    }

    public function testRefused(): void
    {
        // Another client_id, a secret's method (public in no way), no redirect URIs.
        self::assertNull(self::documents(['client_id' => 'https://elsewhere.example/c.json', 'redirect_uris' => ['https://assistant.example/cb']])->read(self::CLIENT_ID));
        self::assertNull(self::documents(['client_id' => self::CLIENT_ID, 'redirect_uris' => ['https://assistant.example/cb'], 'token_endpoint_auth_method' => 'private_key_jwt'])->read(self::CLIENT_ID));
        self::assertNull(self::documents(['client_id' => self::CLIENT_ID, 'redirect_uris' => ['https://assistant.example/cb'], 'token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['private_key_jwt']])->read(self::CLIENT_ID));
        self::assertNull(self::documents(['client_id' => self::CLIENT_ID, 'redirect_uris' => ['https://assistant.example/cb'], 'token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => 'none'])->read(self::CLIENT_ID));
        self::assertNull(self::documents(['client_id' => self::CLIENT_ID])->read(self::CLIENT_ID));
        // Too big, not found, not JSON.
        $big = new ClientMetadataDocuments(new MockHttpClient(new MockResponse(str_repeat(' ', 70000).'{}')), true);
        self::assertNull($big->read(self::CLIENT_ID));
        self::assertNull((new ClientMetadataDocuments(new MockHttpClient(new MockResponse('', ['http_code' => 404])), true))->read(self::CLIENT_ID));
        self::assertNull((new ClientMetadataDocuments(new MockHttpClient(new MockResponse('<html>')), true))->read(self::CLIENT_ID));
    }

    public function testOnlyAnHttpsAddressWithAPath(): void
    {
        $documents = self::documents([]);
        self::assertTrue($documents->isDocumentUrl(self::CLIENT_ID));
        self::assertFalse($documents->isDocumentUrl('http://assistant.example/client.json'));
        self::assertFalse($documents->isDocumentUrl('https://assistant.example/'));
        self::assertFalse($documents->isDocumentUrl('https://assistant.example/c.json#x'));
        self::assertFalse($documents->isDocumentUrl('mdc_0123456789abcdef'));
        self::assertNull($documents->read('mdc_0123456789abcdef'));
    }

    public function testNeverAPrivateAddress(): void
    {
        $documents = new ClientMetadataDocuments(new MockHttpClient(new MockResponse('{}')), false);
        self::assertNull($documents->read('https://127.0.0.1/client.json'));
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function documents(array $document): ClientMetadataDocuments
    {
        return new ClientMetadataDocuments(new MockHttpClient(new MockResponse(json_encode($document, \JSON_THROW_ON_ERROR))), true);
    }
}
