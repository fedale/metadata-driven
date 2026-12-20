<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Assistant;

use App\Module\Assistant\Domain\Block;
use PHPUnit\Framework\TestCase;

final class BlockTest extends TestCase
{
    public function testAProviderReadsItsOwnBlocksOnly(): void
    {
        $messages = [
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => [Block::provider('anthropic', ['type' => 'thinking', 'signature' => 's']), Block::text('Hi')]],
            ['role' => 'user', 'content' => 'And?'],
            // A reply of another provider with nothing else: skipped, the user's messages around it merged.
            ['role' => 'assistant', 'content' => [Block::provider('anthropic', ['type' => 'thinking', 'signature' => 't'])]],
            ['role' => 'user', 'content' => [Block::text('Well?')]],
            ['role' => 'assistant', 'content' => ''],
        ];

        self::assertSame([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => [Block::text('Hi')]],
            ['role' => 'user', 'content' => [Block::text('And?'), Block::text('Well?')]],
        ], Block::forProvider($messages, 'openai'));

        $claude = Block::forProvider($messages, 'anthropic');
        self::assertCount(5, $claude);
        self::assertSame([Block::provider('anthropic', ['type' => 'thinking', 'signature' => 't'])], $claude[3]['content']);
    }

    public function testACallWithoutArgumentsKeepsAnObject(): void
    {
        self::assertEquals(new \stdClass(), Block::toolCall('c1', 'list_objects', [])['input']);
        self::assertSame(['object' => 'project'], Block::toolCall('c1', 'get_record', ['object' => 'project'])['input']);
    }
}
