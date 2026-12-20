<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Assistant;

use DoctrineMigrations\Version20261223100000;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 4).'/migrations/Version20261223100000.php';

/**
 * The migration of the conversations kept to the assistant's own format, and back.
 */
final class ConversationFormatMigrationTest extends TestCase
{
    private const string MESSAGES = '[{"role":"user","content":"Create Apollo"},'
        .'{"role":"assistant","content":[{"type":"thinking","thinking":"","signature":"SIG"},{"type":"text","text":"Sure."},{"type":"tool_use","id":"toolu_1","name":"list_objects","input":{}},{"type":"tool_use","id":"toolu_2","name":"create_record","input":{"object":"project"}}]},'
        .'{"role":"user","content":[{"type":"tool_result","tool_use_id":"toolu_1","content":"{}","is_error":false}]}]';

    private const string PENDING = '[{"type":"tool_use","id":"toolu_2","name":"create_record","input":{"object":"project"}}]';

    public function testUp(): void
    {
        [$messages, $pending] = Version20261223100000::upConversation(self::MESSAGES, self::PENDING);

        self::assertSame('[{"role":"user","content":"Create Apollo"},'
            .'{"role":"assistant","content":[{"type":"provider","provider":"anthropic","data":{"type":"thinking","thinking":"","signature":"SIG"}},{"type":"text","text":"Sure."},{"type":"tool_call","id":"toolu_1","name":"list_objects","input":{}},{"type":"tool_call","id":"toolu_2","name":"create_record","input":{"object":"project"}}]},'
            .'{"role":"user","content":[{"type":"tool_result","call_id":"toolu_1","content":"{}","is_error":false}]}]', $messages);
        self::assertSame('[{"type":"tool_call","id":"toolu_2","name":"create_record","input":{"object":"project"}}]', $pending);

        // Twice is once.
        self::assertSame([$messages, $pending], Version20261223100000::upConversation($messages, $pending));
        self::assertSame(['[]', null], Version20261223100000::upConversation('[]', null));
    }

    public function testDownIsUpUndone(): void
    {
        [$messages, $pending] = Version20261223100000::upConversation(self::MESSAGES, self::PENDING);

        self::assertSame([self::MESSAGES, self::PENDING], Version20261223100000::downConversation($messages, $pending));
    }
}
