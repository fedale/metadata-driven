<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 2 of docs/internal/app-package-plan.md: the workspace's navigation, the sections of its
 * home page.
 */
final class Version20261204140000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'The navigation of a workspace: sections of objects, forms and grid views';
    }

    public function up(Schema $schema): void
    {
        // A workspace's, as every table of a workspace: workspace_id set by the trigger, read
        // through row-level security. Kept out of the ORM mapping (doctrine.dbal.schema_filter):
        // DbalNavigationRepository reads and writes them.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.metadata_navigation_section (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                name VARCHAR(50) NOT NULL,
                label VARCHAR(100) NOT NULL,
                position INT NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_metadata_navigation_section_name ON core.metadata_navigation_section (workspace_id, name)');

        // One item per object, form or view in the whole navigation: exactly one of the three
        // columns is set, and the item goes with what it points at.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.metadata_navigation_item (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                section_id UUID NOT NULL,
                object_id UUID DEFAULT NULL,
                form_id UUID DEFAULT NULL,
                view_id UUID DEFAULT NULL,
                position INT NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_metadata_navigation_item_target CHECK (num_nonnulls(object_id, form_id, view_id) = 1)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_metadata_navigation_item_section ON core.metadata_navigation_item (section_id, position)');
        foreach (['object', 'form', 'view'] as $target) {
            $this->addSql(\sprintf('CREATE UNIQUE INDEX uniq_metadata_navigation_item_%1$s ON core.metadata_navigation_item (%1$s_id) WHERE %1$s_id IS NOT NULL', $target));
            $this->addSql(\sprintf('ALTER TABLE core.metadata_navigation_item ADD CONSTRAINT fk_metadata_navigation_item_%1$s FOREIGN KEY (%1$s_id) REFERENCES core.metadata_%1$s (id) ON DELETE CASCADE', $target));
        }
        $this->addSql('ALTER TABLE core.metadata_navigation_item ADD CONSTRAINT fk_metadata_navigation_item_section FOREIGN KEY (section_id) REFERENCES core.metadata_navigation_section (id) ON DELETE CASCADE');

        // The objects nobody opens on their own (a junction, a lookup list): left out of the home
        // page's "Other".
        $this->addSql(<<<'SQL'
            CREATE TABLE core.metadata_navigation_hidden (
                object_id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                PRIMARY KEY (object_id)
            )
            SQL);
        $this->addSql('ALTER TABLE core.metadata_navigation_hidden ADD CONSTRAINT fk_metadata_navigation_hidden_object FOREIGN KEY (object_id) REFERENCES core.metadata_object (id) ON DELETE CASCADE');

        foreach (['metadata_navigation_section', 'metadata_navigation_item', 'metadata_navigation_hidden'] as $table) {
            $this->addSql(\sprintf('ALTER TABLE core.%1$s ADD CONSTRAINT fk_%1$s_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE', $table));
            $this->addSql(\sprintf('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.%s FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.%1$s USING (%2$s) WITH CHECK (%2$s)', $table, self::CONDITION));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.metadata_navigation_hidden');
        $this->addSql('DROP TABLE core.metadata_navigation_item');
        $this->addSql('DROP TABLE core.metadata_navigation_section');
    }
}
