<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 3 of docs/internal/mcp-plan.md: the drafts of packages an assistant writes through the
 * MCP server, each its owner's (a member, or an API key), until it is installed or deleted.
 */
final class Version20261221100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'Drafts of packages, written by assistants';
    }

    public function up(Schema $schema): void
    {
        // A draft: its files by path in the package (package.yaml, objects/deal.yaml, seeds/x.csv),
        // as text. owner: the member's email, or "key:<id>" for an API key.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.package_draft (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                owner VARCHAR(200) NOT NULL,
                name VARCHAR(100) NOT NULL,
                files JSONB DEFAULT '{}' NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_package_draft_owner_name ON core.package_draft (workspace_id, owner, name)');
        $this->addSql('ALTER TABLE core.package_draft ADD CONSTRAINT fk_package_draft_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.package_draft FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.package_draft ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.package_draft FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.package_draft USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.package_draft');
    }
}
