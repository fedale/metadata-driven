<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 0 of docs/internal/rest-api-plan.md: the workspace's API keys, each acting as a role.
 */
final class Version20261205092103 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'The API keys';
    }

    public function up(Schema $schema): void
    {
        // A workspace's, as core.record_activity: its workspace_id set by the trigger, read through
        // row-level security; kept out of the ORM mapping (doctrine.dbal.schema_filter). The
        // secret is kept as its SHA-256 only (32 random bytes: no salt needed); the prefix, in
        // clear, finds the key. A revoked key stays, for its history.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.api_key (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                name VARCHAR(100) NOT NULL,
                role VARCHAR(64) NOT NULL,
                prefix VARCHAR(16) NOT NULL,
                secret_hash VARCHAR(64) NOT NULL,
                created_by VARCHAR(180) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                last_used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                last_used_ip VARCHAR(45) DEFAULT NULL,
                revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_api_key_prefix ON core.api_key (prefix)');
        $this->addSql('CREATE INDEX idx_api_key_workspace ON core.api_key (workspace_id, created_at DESC)');
        $this->addSql('ALTER TABLE core.api_key ADD CONSTRAINT fk_api_key_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.api_key FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.api_key ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.api_key FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.api_key USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.api_key');
    }
}
