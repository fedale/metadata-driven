<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 1 of docs/internal/system-admin-log-plan.md: the system admins' log, read on the console.
 */
final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The system admins\' log';
    }

    public function up(Schema $schema): void
    {
        // The system's, not a workspace's: no workspace_id trigger, no row-level security. The
        // workspace is kept by id and by slug, with no foreign key: the lines of a deleted
        // workspace stay, and say which one it was. Written by SystemAdminLogTableHandler (Monolog),
        // read with DBAL; kept out of the ORM mapping (doctrine.dbal.schema_filter).
        $this->addSql(<<<'SQL'
            CREATE TABLE core.system_admin_log (
                id BIGINT GENERATED ALWAYS AS IDENTITY NOT NULL,
                at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                actor VARCHAR(180) NOT NULL,
                action VARCHAR(100) NOT NULL,
                outcome VARCHAR(20) NOT NULL,
                workspace_id UUID DEFAULT NULL,
                workspace_slug VARCHAR(63) DEFAULT NULL,
                subject JSONB NOT NULL DEFAULT '{}',
                details JSONB NOT NULL DEFAULT '{}',
                source JSONB NOT NULL DEFAULT '{}',
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_system_admin_log_at ON core.system_admin_log (at DESC)');
        $this->addSql('CREATE INDEX idx_system_admin_log_workspace ON core.system_admin_log (workspace_id, at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.system_admin_log');
    }
}
