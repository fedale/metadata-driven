<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Shared\Mcp\McpResources;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * metadata-driven://platform: describe_platform's answer, for a person to attach to a conversation.
 */
#[AutoconfigureTag(McpResources::TAG)]
final readonly class PlatformResource implements McpResources
{
    private const string URI = self::SCHEME.'platform';

    public function __construct(
        private PlatformGuide $guide,
    ) {
    }

    public function list(): array
    {
        return [[
            'uri' => self::URI,
            'name' => 'platform',
            'title' => 'How to build on metadata-driven',
            'description' => 'The package format, the field types, how views, forms and workflows are written, the schemas and an example package.',
            'mimeType' => 'application/json',
        ]];
    }

    public function templates(): array
    {
        return [];
    }

    public function read(string $uri): ?array
    {
        return self::URI === $uri
            ? ['mimeType' => 'application/json', 'text' => json_encode($this->guide->describe(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)]
            : null;
    }
}
