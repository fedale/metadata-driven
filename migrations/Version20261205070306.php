<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 0 of docs/internal/audit-timeline-plan.md: a line per record written, in the
 * transaction of the write.
 */
final class Version20261205070306 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'The activity of the records';
    }

    public function up(Schema $schema): void
    {
        // A workspace's, as core.notification: its workspace_id set by the trigger, read through
        // row-level security. No foreign key but the workspace's: a record, an object or a user
        // deleted leaves its lines readable. Kept out of the ORM mapping
        // (doctrine.dbal.schema_filter).
        $this->addSql(<<<'SQL'
            CREATE TABLE core.record_activity (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                object_id UUID NOT NULL,
                object_name VARCHAR(50) NOT NULL,
                record_id TEXT NOT NULL,
                action VARCHAR(10) NOT NULL,
                changed_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                actor VARCHAR(180) DEFAULT NULL,
                path VARCHAR(20) NOT NULL,
                path_ref VARCHAR(200) DEFAULT NULL,
                path_label VARCHAR(200) DEFAULT NULL,
                changes JSONB NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_record_activity_record ON core.record_activity (workspace_id, object_id, record_id, changed_at DESC)');
        $this->addSql('CREATE INDEX idx_record_activity_time ON core.record_activity (workspace_id, changed_at DESC)');
        $this->addSql('CREATE INDEX idx_record_activity_actor ON core.record_activity (workspace_id, actor, changed_at DESC)');
        $this->addSql('ALTER TABLE core.record_activity ADD CONSTRAINT fk_record_activity_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.record_activity FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.record_activity ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.record_activity FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.record_activity USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.record_activity');
    }
}
