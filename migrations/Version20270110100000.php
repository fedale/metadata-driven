<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 2 of docs/internal/messaging-plan.md: the reactions to the messages.
 */
final class Version20270110100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'Reactions to the messages between members';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE core.message_reaction (
                message_id UUID NOT NULL,
                user_id UUID NOT NULL,
                emoji VARCHAR(32) NOT NULL,
                workspace_id UUID NOT NULL,
                created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (message_id, user_id, emoji)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_message_reaction_workspace ON core.message_reaction (workspace_id)');
        $this->addSql('CREATE INDEX idx_message_reaction_user ON core.message_reaction (user_id)');
        $this->addSql('ALTER TABLE core.message_reaction ADD CONSTRAINT fk_message_reaction_message FOREIGN KEY (message_id) REFERENCES core.message (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.message_reaction ADD CONSTRAINT fk_message_reaction_user FOREIGN KEY (user_id) REFERENCES core.app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.message_reaction ADD CONSTRAINT fk_message_reaction_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.message_reaction FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.message_reaction ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.message_reaction FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.message_reaction USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.message_reaction');
    }
}
