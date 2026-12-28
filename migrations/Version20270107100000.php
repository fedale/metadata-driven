<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 2 of docs/internal/blocks-plan.md: which blocks a workspace puts in each region of its pages.
 */
final class Version20270107100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'Layouts of the blocks';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE core.block_layout (
                workspace_id UUID NOT NULL,
                region VARCHAR(31) NOT NULL,
                area VARCHAR(31) NOT NULL,
                blocks JSONB NOT NULL,
                PRIMARY KEY (workspace_id, region, area)
            )
            SQL);
        $this->addSql('ALTER TABLE core.block_layout ADD CONSTRAINT fk_block_layout_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.block_layout FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.block_layout ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.block_layout FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.block_layout USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.block_layout');
    }
}
