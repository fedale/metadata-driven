<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The system fields (App\Module\Metadata\Contract\Dto\SystemField): every object, archived ones
 * included, gets the Yes / No fields active, listed and visible, true by default, after its own
 * fields; its table gets their columns, BOOLEAN DEFAULT true, true for the records already there.
 *
 * An object already holding an active Yes / No field of one of these names keeps it, as the
 * system field: its id, label, settings and values stay (an empty value becomes true), and what
 * names it (forms, views, conditions, workflows) goes on naming it. Any other field of such a
 * name (of another type, or archived) stops the migration: rename or purge it first.
 */
final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The system fields active, listed and visible on every object';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                object RECORD;
                field RECORD;
                system_name TEXT;
                system_label TEXT;
                next_position INT;
                qualified TEXT;
            BEGIN
                FOR object IN
                    SELECT o.id, o.workspace_id, o.name, o.table_name, w.data_schema
                    FROM core.metadata_object o JOIN core.workspace w ON w.id = o.workspace_id
                    ORDER BY o.workspace_id, o.name
                LOOP
                    qualified := format('%I.%I', object.data_schema, object.table_name);
                    FOREACH system_name IN ARRAY ARRAY['active', 'listed', 'visible'] LOOP
                        system_label := initcap(system_name);
                        SELECT f.id, f.type, f.is_archived, f.is_required, f.is_unique INTO field
                        FROM core.metadata_field f WHERE f.object_id = object.id AND f.name = system_name;
                        IF FOUND THEN
                            IF field.type <> 'boolean' OR field.is_archived OR field.is_required OR field.is_unique THEN
                                RAISE EXCEPTION 'Field "%.%" (%) takes the name of a system field: rename or purge it first.', object.name, system_name, field.type;
                            END IF;
                            UPDATE core.metadata_field
                            SET is_system = true,
                                settings = settings || '{"default": true}'::jsonb,
                                updated_at = LOCALTIMESTAMP(0)
                            WHERE id = field.id;
                            EXECUTE format('UPDATE %s SET %I = true WHERE %I IS NULL', qualified, system_name, system_name);
                            EXECUTE format('ALTER TABLE %s ALTER COLUMN %I SET DEFAULT true', qualified, system_name);
                        ELSE
                            SELECT COALESCE(MAX(position) + 1, 0) INTO next_position FROM core.metadata_field WHERE object_id = object.id;
                            INSERT INTO core.metadata_field (id, object_id, workspace_id, name, column_name, type, label, is_required, is_unique, settings, position, is_system, is_archived, created_at, updated_at)
                            VALUES (gen_random_uuid(), object.id, object.workspace_id, system_name, system_name, 'boolean', system_label, false, false, '{"default": true, "display": "checkbox"}'::jsonb, next_position, true, false, LOCALTIMESTAMP(0), LOCALTIMESTAMP(0));
                            -- The default fills the rows already there.
                            EXECUTE format('ALTER TABLE %s ADD COLUMN IF NOT EXISTS %I BOOLEAN DEFAULT true', qualified, system_name);
                        END IF;
                    END LOOP;
                END LOOP;
            END
            $$
            SQL);
    }

    public function down(Schema $schema): void
    {
        // The columns and their values stay: the fields become the objects' own again.
        $this->addSql("UPDATE core.metadata_field SET is_system = false WHERE is_system AND name IN ('active', 'listed', 'visible')");
    }
}
