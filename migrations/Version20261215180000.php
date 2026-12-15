<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The record policies (App\Module\Access\Application\Policy\RecordPolicies): the conditions a
 * role puts on an action on an object's records, in a table next to fedale/rbac-bundle's, in
 * every workspace's RBAC schema and in the one of the sessions of no workspace (empty there, as
 * its RBAC tables are). WorkspaceProvisioner creates it in the schemas of the workspaces to come.
 */
final class Version20261215180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The record policies, in every RBAC schema';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                rbac TEXT;
            BEGIN
                FOR rbac IN SELECT rbac_schema FROM core.workspace UNION SELECT 'no_workspace_rbac' LOOP
                    EXECUTE format('CREATE TABLE %I.record_policy (role VARCHAR(64) NOT NULL, object VARCHAR(64) NOT NULL, action VARCHAR(16) NOT NULL, item_rule JSON DEFAULT NULL, fields JSON DEFAULT NULL, validation JSON DEFAULT NULL, presets JSON DEFAULT ''{}'' NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (role, object, action))', rbac);
                    EXECUTE format('CREATE INDEX idx_record_policy_object ON %I.record_policy (object, action)', rbac);
                END LOOP;
            END
            $$
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                rbac TEXT;
            BEGIN
                FOR rbac IN SELECT rbac_schema FROM core.workspace UNION SELECT 'no_workspace_rbac' LOOP
                    EXECUTE format('DROP TABLE IF EXISTS %I.record_policy', rbac);
                END LOOP;
            END
            $$
            SQL);
    }
}
