<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 4 of docs/internal/mcp-plan.md, the assistant in the application: each member's
 * conversations with it, and the tokens it used per workspace and day, which the plan's monthly
 * budget counts.
 */
final class Version20261222100000 extends AbstractMigration
{
    private const array TABLES = ['assistant_conversation', 'assistant_usage'];

    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'The assistant in the application: conversations and usage';
    }

    public function up(Schema $schema): void
    {
        // A conversation: owner the member's email; messages as the Claude API takes them back
        // (thinking blocks and their signatures untouched); pending, the tool calls waiting for the
        // member's yes or no. JSON, not JSONB: the text kept as written, its keys in their order,
        // so that the history goes back to the API exactly as it came.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.assistant_conversation (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                owner VARCHAR(180) NOT NULL,
                title VARCHAR(200) NOT NULL,
                messages JSON DEFAULT '[]' NOT NULL,
                pending JSON DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_assistant_conversation_owner ON core.assistant_conversation (workspace_id, owner, updated_at)');
        $this->addSql('ALTER TABLE core.assistant_conversation ADD CONSTRAINT fk_assistant_conversation_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('CREATE TABLE core.assistant_usage (workspace_id UUID NOT NULL, day DATE NOT NULL, tokens BIGINT NOT NULL, PRIMARY KEY (workspace_id, day))');
        $this->addSql('ALTER TABLE core.assistant_usage ADD CONSTRAINT fk_assistant_usage_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.%s FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.%1$s USING (%2$s) WITH CHECK (%2$s)', $table, self::CONDITION));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            $this->addSql(\sprintf('DROP TABLE core.%s', $table));
        }
    }
}
