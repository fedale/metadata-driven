<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The groups of objects: named sets an admin builds on /admin/objects/groups, an object in any
 * number of them.
 */
final class Version20261218100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'The groups of objects of a workspace';
    }

    public function up(Schema $schema): void
    {
        // A workspace's, as every table of a workspace: workspace_id set by the trigger, read
        // through row-level security. Kept out of the ORM mapping (doctrine.dbal.schema_filter):
        // DbalObjectGroupRepository reads and writes them. Not in the metadata snapshot, so no
        // revision trigger: every read goes to the database.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.metadata_object_group (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                name VARCHAR(50) NOT NULL,
                label VARCHAR(100) NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_metadata_object_group_name ON core.metadata_object_group (workspace_id, name)');

        // An object once per group; both sides take their rows with them.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.metadata_object_group_member (
                group_id UUID NOT NULL,
                object_id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                PRIMARY KEY (group_id, object_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_metadata_object_group_member_object ON core.metadata_object_group_member (object_id)');
        $this->addSql('ALTER TABLE core.metadata_object_group_member ADD CONSTRAINT fk_metadata_object_group_member_group FOREIGN KEY (group_id) REFERENCES core.metadata_object_group (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.metadata_object_group_member ADD CONSTRAINT fk_metadata_object_group_member_object FOREIGN KEY (object_id) REFERENCES core.metadata_object (id) ON DELETE CASCADE');

        foreach (['metadata_object_group', 'metadata_object_group_member'] as $table) {
            $this->addSql(\sprintf('ALTER TABLE core.%1$s ADD CONSTRAINT fk_%1$s_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE', $table));
            $this->addSql(\sprintf('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.%s FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.%1$s USING (%2$s) WITH CHECK (%2$s)', $table, self::CONDITION));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.metadata_object_group_member');
        $this->addSql('DROP TABLE core.metadata_object_group');
    }
}
