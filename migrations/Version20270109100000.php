<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 1 of docs/internal/messaging-plan.md: the conversations between members.
 */
final class Version20270109100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'Conversations and messages between members';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE core.conversation (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                kind VARCHAR(10) NOT NULL,
                name VARCHAR(100) DEFAULT NULL,
                direct_key VARCHAR(73) DEFAULT NULL,
                last_position INT DEFAULT 0 NOT NULL,
                revision INT DEFAULT 0 NOT NULL,
                created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                last_message_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_conversation_kind CHECK ((kind = 'direct' AND direct_key IS NOT NULL AND name IS NULL) OR (kind = 'group' AND direct_key IS NULL AND name IS NOT NULL))
            )
            SQL);
        // The two members' ids: one conversation for each pair.
        $this->addSql('CREATE UNIQUE INDEX uniq_conversation_direct ON core.conversation (workspace_id, direct_key)');

        $this->addSql(<<<'SQL'
            CREATE TABLE core.conversation_participant (
                conversation_id UUID NOT NULL,
                user_id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                joined_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                last_read_position INT DEFAULT 0 NOT NULL,
                notified_position INT DEFAULT 0 NOT NULL,
                PRIMARY KEY (conversation_id, user_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_conversation_participant_member ON core.conversation_participant (workspace_id, user_id)');
        $this->addSql('CREATE INDEX idx_conversation_participant_user ON core.conversation_participant (user_id)');
        $this->addSql('ALTER TABLE core.conversation_participant ADD CONSTRAINT fk_conversation_participant_conversation FOREIGN KEY (conversation_id) REFERENCES core.conversation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.conversation_participant ADD CONSTRAINT fk_conversation_participant_user FOREIGN KEY (user_id) REFERENCES core.app_user (id) ON DELETE CASCADE');

        $this->addSql(<<<'SQL'
            CREATE TABLE core.message (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                conversation_id UUID NOT NULL,
                author_id UUID DEFAULT NULL,
                position INT NOT NULL,
                revision INT NOT NULL,
                reply_to_id UUID DEFAULT NULL,
                body TEXT NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                edited_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_message_position ON core.message (conversation_id, position)');
        $this->addSql('CREATE INDEX idx_message_revision ON core.message (conversation_id, revision)');
        $this->addSql('CREATE INDEX idx_message_workspace ON core.message (workspace_id)');
        $this->addSql('CREATE INDEX idx_message_author ON core.message (author_id)');
        $this->addSql('CREATE INDEX idx_message_reply_to ON core.message (reply_to_id) WHERE reply_to_id IS NOT NULL');
        $this->addSql('ALTER TABLE core.message ADD CONSTRAINT fk_message_conversation FOREIGN KEY (conversation_id) REFERENCES core.conversation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.message ADD CONSTRAINT fk_message_author FOREIGN KEY (author_id) REFERENCES core.app_user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE core.message ADD CONSTRAINT fk_message_reply_to FOREIGN KEY (reply_to_id) REFERENCES core.message (id) ON DELETE SET NULL');

        foreach (['conversation', 'conversation_participant', 'message'] as $table) {
            $this->addSql(\sprintf('ALTER TABLE core.%1$s ADD CONSTRAINT fk_%1$s_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE', $table));
            $this->addSql(\sprintf('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.%s FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.%1$s USING (%2$s) WITH CHECK (%2$s)', $table, self::CONDITION));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.message');
        $this->addSql('DROP TABLE core.conversation_participant');
        $this->addSql('DROP TABLE core.conversation');
    }
}
