<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The sessions' registry (docs/access.md, "Your sessions"): one row per browser signed in, global
 * like the accounts (no row-level security: an account's list spans its workspaces). It replaces
 * the stamp of one session per account on core.app_user.
 */
final class Version20261128140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The sessions\' registry (core.user_session), instead of the session stamp of the accounts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE core.user_session (id VARCHAR(32) NOT NULL, user_id UUID NOT NULL, workspace_id UUID DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, active_until TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, remember_me_series VARCHAR(88) DEFAULT NULL, ip VARCHAR(45) DEFAULT NULL, user_agent VARCHAR(255) DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_user_session_user ON core.user_session (user_id, active_until)');
        $this->addSql('CREATE UNIQUE INDEX uniq_user_session_series ON core.user_session (remember_me_series)');
        $this->addSql('ALTER TABLE core.user_session ADD CONSTRAINT fk_user_session_user FOREIGN KEY (user_id) REFERENCES core.app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.user_session ADD CONSTRAINT fk_user_session_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.app_user DROP session_stamp');
        $this->addSql('ALTER TABLE core.app_user DROP session_active_until');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user ADD session_stamp VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user ADD session_active_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('DROP TABLE core.user_session');
    }
}
