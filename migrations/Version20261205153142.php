<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 4 of docs/internal/rest-api-plan.md: personal tokens, API keys acting as their member
 * (owner) within a scope, with no role.
 */
final class Version20261205153142 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Personal API tokens';
    }

    public function up(Schema $schema): void
    {
        // A key acts as a role, a personal token as its owner: one or the other, never both. The
        // scope narrows a personal token to reading; a key's is always "write" (its role says).
        $this->addSql('ALTER TABLE core.api_key ALTER COLUMN role DROP NOT NULL');
        $this->addSql('ALTER TABLE core.api_key ADD owner VARCHAR(180) DEFAULT NULL');
        $this->addSql("ALTER TABLE core.api_key ADD scope VARCHAR(10) DEFAULT 'write' NOT NULL");
        $this->addSql('ALTER TABLE core.api_key ADD CONSTRAINT chk_api_key_kind CHECK ((role IS NULL) <> (owner IS NULL))');
        $this->addSql("ALTER TABLE core.api_key ADD CONSTRAINT chk_api_key_scope CHECK (scope IN ('read', 'write') AND (owner IS NOT NULL OR scope = 'write'))");
        $this->addSql('CREATE INDEX idx_api_key_owner ON core.api_key (workspace_id, owner) WHERE owner IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM core.api_key WHERE owner IS NOT NULL');
        $this->addSql('DROP INDEX core.idx_api_key_owner');
        $this->addSql('ALTER TABLE core.api_key DROP CONSTRAINT chk_api_key_scope');
        $this->addSql('ALTER TABLE core.api_key DROP CONSTRAINT chk_api_key_kind');
        $this->addSql('ALTER TABLE core.api_key DROP scope');
        $this->addSql('ALTER TABLE core.api_key DROP owner');
        $this->addSql('ALTER TABLE core.api_key ALTER COLUMN role SET NOT NULL');
    }
}
