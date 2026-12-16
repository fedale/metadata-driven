<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * record_policy becomes auth_record_policy, next to the other tables of the roles (auth_*), in
 * every workspace's schema; and no_workspace_rbac goes, the empty tables fedale/rbac-bundle read in
 * the sessions with no workspace: the application answers "no permission" there without reading
 * any (App\Shared\Infrastructure\Workspace\WorkspaceItemStorage and its siblings).
 *
 * The code and this migration go together.
 */
final class Version20261216140000 extends AbstractMigration
{
    /** The empty tables, as they were. */
    private const array NO_WORKSPACE_DDL = [
        'CREATE TABLE no_workspace_rbac.auth_rule (name VARCHAR(64) NOT NULL, service_id VARCHAR(255) DEFAULT NULL, expression TEXT DEFAULT NULL, data JSON DEFAULT \'[]\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (name))',
        'CREATE TABLE no_workspace_rbac.auth_item (name VARCHAR(64) NOT NULL, type VARCHAR(32) NOT NULL, description TEXT DEFAULT NULL, data JSON DEFAULT \'[]\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, rule_name VARCHAR(64) DEFAULT NULL, PRIMARY KEY (name))',
        'CREATE INDEX idx_auth_item_type ON no_workspace_rbac.auth_item (type)',
        'CREATE INDEX IDX_313DC5AADE72171 ON no_workspace_rbac.auth_item (rule_name)',
        'CREATE TABLE no_workspace_rbac.auth_item_child (parent VARCHAR(64) NOT NULL, child VARCHAR(64) NOT NULL, PRIMARY KEY (parent, child))',
        'CREATE INDEX IDX_1611424D3D8E604F ON no_workspace_rbac.auth_item_child (parent)',
        'CREATE INDEX IDX_1611424D22B35429 ON no_workspace_rbac.auth_item_child (child)',
        'CREATE TABLE no_workspace_rbac.auth_assignment (user_id VARCHAR(255) NOT NULL, tenant_id VARCHAR(64) DEFAULT \'global\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, item_name VARCHAR(64) NOT NULL, PRIMARY KEY (item_name, user_id, tenant_id))',
        'CREATE INDEX idx_auth_assignment_user ON no_workspace_rbac.auth_assignment (user_id, tenant_id)',
        'CREATE INDEX IDX_2EC0490E96133AFD ON no_workspace_rbac.auth_assignment (item_name)',
        'ALTER TABLE no_workspace_rbac.auth_assignment ADD CONSTRAINT FK_2EC0490E96133AFD FOREIGN KEY (item_name) REFERENCES no_workspace_rbac.auth_item (name) ON DELETE CASCADE NOT DEFERRABLE',
        'ALTER TABLE no_workspace_rbac.auth_item ADD CONSTRAINT FK_313DC5AADE72171 FOREIGN KEY (rule_name) REFERENCES no_workspace_rbac.auth_rule (name) ON DELETE SET NULL NOT DEFERRABLE',
        'ALTER TABLE no_workspace_rbac.auth_item_child ADD CONSTRAINT FK_1611424D3D8E604F FOREIGN KEY (parent) REFERENCES no_workspace_rbac.auth_item (name) ON DELETE CASCADE NOT DEFERRABLE',
        'ALTER TABLE no_workspace_rbac.auth_item_child ADD CONSTRAINT FK_1611424D22B35429 FOREIGN KEY (child) REFERENCES no_workspace_rbac.auth_item (name) ON DELETE CASCADE NOT DEFERRABLE',
        'CREATE TABLE no_workspace_rbac.record_policy (role VARCHAR(64) NOT NULL, object VARCHAR(64) NOT NULL, action VARCHAR(16) NOT NULL, item_rule JSON DEFAULT NULL, fields JSON DEFAULT NULL, validation JSON DEFAULT NULL, presets JSON DEFAULT \'{}\' NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (role, object, action))',
        'CREATE INDEX idx_record_policy_object ON no_workspace_rbac.record_policy (object, action)',
    ];

    public function getDescription(): string
    {
        return 'record_policy renamed auth_record_policy; the empty RBAC tables of no_workspace_rbac dropped';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP SCHEMA no_workspace_rbac CASCADE');
        $this->renamePolicies('record_policy', 'auth_record_policy');
    }

    public function down(Schema $schema): void
    {
        $this->renamePolicies('auth_record_policy', 'record_policy');
        $this->addSql('CREATE SCHEMA no_workspace_rbac');
        foreach (self::NO_WORKSPACE_DDL as $statement) {
            $this->addSql($statement);
        }
    }

    private function renamePolicies(string $from, string $to): void
    {
        $this->addSql(\sprintf(<<<'SQL'
            DO $$
            DECLARE
                target TEXT;
            BEGIN
                FOR target IN SELECT data_schema FROM core.workspace LOOP
                    EXECUTE format('ALTER TABLE %%I.%1$s RENAME TO %2$s', target);
                    EXECUTE format('ALTER INDEX %%I.%1$s_pkey RENAME TO %2$s_pkey', target);
                    EXECUTE format('ALTER INDEX %%I.idx_%1$s_object RENAME TO idx_%2$s_object', target);
                END LOOP;
            END
            $$
            SQL, $from, $to));
    }
}
