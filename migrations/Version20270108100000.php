<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 3 of docs/internal/blocks-plan.md: the blocks a workspace makes for itself.
 */
final class Version20270108100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'Blocks of the workspaces';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE core.block (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                name VARCHAR(63) NOT NULL,
                source TEXT NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_block_name ON core.block (workspace_id, name)');
        $this->addSql('ALTER TABLE core.block ADD CONSTRAINT fk_block_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.block FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.block ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.block FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.block USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.block');
    }
}
