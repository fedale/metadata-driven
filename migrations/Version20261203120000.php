<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 0 of docs/internal/workspace-domains-plan.md: a domain of its own per workspace.
 */
final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A domain of its own per workspace';
    }

    public function up(Schema $schema): void
    {
        // One domain per workspace, in lower case (punycode for an international one), unique
        // across the installation. It answers once verified_at is set, until its TXT record has
        // been missing for the grace period (failing_since). The system's table: no row-level
        // security, read before any workspace is selected (WorkspaceRegistry). Kept out of the ORM
        // mapping (doctrine.dbal.schema_filter).
        $this->addSql(<<<'SQL'
            CREATE TABLE core.workspace_domain (
                workspace_id UUID NOT NULL,
                domain VARCHAR(253) NOT NULL,
                token VARCHAR(64) NOT NULL,
                verified_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                last_checked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                failing_since TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (workspace_id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_workspace_domain_domain ON core.workspace_domain (domain)');
        $this->addSql('ALTER TABLE core.workspace_domain ADD CONSTRAINT fk_workspace_domain_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.workspace_domain');
    }
}
