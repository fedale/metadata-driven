<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One schema per workspace, data_<id> (the last 12 hexadecimal digits of its id): fedale/rbac-bundle's
 * tables and the record policies move next to the record tables, the RBAC schemas go, and so does
 * core.workspace.rbac_schema. The first workspace's "data" and the others' "t_<id>_data" are renamed.
 *
 * The code and this migration go together: the sessions' search_path names the schema.
 */
final class Version20261216100000 extends AbstractMigration
{
    private const string TABLES = "ARRAY['auth_rule', 'auth_item', 'auth_item_child', 'auth_assignment', 'record_policy']";

    public function getDescription(): string
    {
        return 'One schema per workspace, data_<id>, with its RBAC tables and record policies';
    }

    public function up(Schema $schema): void
    {
        // No CASCADE on the RBAC schema: something else put there stops the migration, as does a
        // table loaded by hand under the name of one of the five.
        $this->addSql(\sprintf(<<<'SQL'
            DO $$
            DECLARE
                entry RECORD;
                name TEXT;
                target TEXT;
            BEGIN
                FOR entry IN SELECT id, data_schema, rbac_schema FROM core.workspace LOOP
                    FOREACH name IN ARRAY %s LOOP
                        EXECUTE format('ALTER TABLE %%I.%%I SET SCHEMA %%I', entry.rbac_schema, name, entry.data_schema);
                    END LOOP;
                    EXECUTE format('DROP SCHEMA %%I', entry.rbac_schema);
                    target := 'data_' || right(replace(entry.id::text, '-', ''), 12);
                    EXECUTE format('ALTER SCHEMA %%I RENAME TO %%I', entry.data_schema, target);
                    UPDATE core.workspace SET data_schema = target WHERE id = entry.id;
                END LOOP;
            END
            $$
            SQL, self::TABLES));
        $this->addSql('ALTER TABLE core.workspace DROP rbac_schema');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.workspace ADD rbac_schema VARCHAR(63)');
        $this->addSql(\sprintf(<<<'SQL'
            DO $$
            DECLARE
                entry RECORD;
                name TEXT;
                base TEXT;
                data_name TEXT;
                rbac_name TEXT;
            BEGIN
                FOR entry IN SELECT id, data_schema, row_number() OVER (ORDER BY created_at, id) AS position FROM core.workspace LOOP
                    base := CASE WHEN entry.position = 1 THEN '' ELSE 't_' || right(replace(entry.id::text, '-', ''), 12) || '_' END;
                    data_name := base || 'data';
                    rbac_name := base || 'rbac';
                    EXECUTE format('CREATE SCHEMA %%I', rbac_name);
                    FOREACH name IN ARRAY %s LOOP
                        EXECUTE format('ALTER TABLE %%I.%%I SET SCHEMA %%I', entry.data_schema, name, rbac_name);
                    END LOOP;
                    IF entry.data_schema <> data_name THEN
                        EXECUTE format('ALTER SCHEMA %%I RENAME TO %%I', entry.data_schema, data_name);
                    END IF;
                    UPDATE core.workspace SET data_schema = data_name, rbac_schema = rbac_name WHERE id = entry.id;
                END LOOP;
            END
            $$
            SQL, self::TABLES));
        $this->addSql('ALTER TABLE core.workspace ALTER rbac_schema SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_workspace_rbac_schema ON core.workspace (rbac_schema)');
    }
}
