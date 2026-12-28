<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\Plans;
use App\Shared\Workspace\SystemConsole;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceAdministration;
use App\Shared\Workspace\WorkspaceContents;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Cache\CacheKeys;
use Fedale\RbacBundle\FedaleRbacBundle;
use League\Flysystem\FilesystemOperator;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Creates, suspends, resumes and deletes workspaces, in the system session only
 * (WorkspaceSwitcher::system()): where row-level security applies, a workspace's session may not
 * write another workspace's rows.
 *
 * A workspace is its row of core.workspace, its row of core.metadata_state, its data schema with
 * fedale/rbac-bundle's tables, the record policies and the portal's tables (the Schema module adds the record tables,
 * from the workspace's metadata). It starts with no objects, members or permissions: workspace:create
 * adds its permissions, its first admin and a package if asked.
 */
final class WorkspaceProvisioner implements WorkspaceAdministration
{
    private const string SLUG = '/^[a-z0-9][a-z0-9-]{0,62}$/';

    /** The size of core.workspace.name. */
    private const int MAX_NAME_LENGTH = 255;

    /**
     * fedale/rbac-bundle's tables, as migration Version20261021040733 created them and
     * Version20261114100000 changed them (auth_assignment.tenant_id, bundle 1.2), in the
     * schema %1$s. When the bundle's mapping changes, a migration changes every workspace's
     * schema, and this with it.
     */
    private const array RBAC_DDL = [
        'CREATE TABLE %1$s.auth_rule (name VARCHAR(64) NOT NULL, service_id VARCHAR(255) DEFAULT NULL, expression TEXT DEFAULT NULL, data JSON DEFAULT \'[]\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (name))',
        'CREATE TABLE %1$s.auth_item (name VARCHAR(64) NOT NULL, type VARCHAR(32) NOT NULL, description TEXT DEFAULT NULL, data JSON DEFAULT \'[]\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, rule_name VARCHAR(64) DEFAULT NULL, PRIMARY KEY (name))',
        'CREATE INDEX idx_auth_item_type ON %1$s.auth_item (type)',
        'CREATE INDEX IDX_313DC5AADE72171 ON %1$s.auth_item (rule_name)',
        'CREATE TABLE %1$s.auth_item_child (parent VARCHAR(64) NOT NULL, child VARCHAR(64) NOT NULL, PRIMARY KEY (parent, child))',
        'CREATE INDEX IDX_1611424D3D8E604F ON %1$s.auth_item_child (parent)',
        'CREATE INDEX IDX_1611424D22B35429 ON %1$s.auth_item_child (child)',
        'CREATE TABLE %1$s.auth_assignment (user_id VARCHAR(255) NOT NULL, tenant_id VARCHAR(64) DEFAULT \'global\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, item_name VARCHAR(64) NOT NULL, PRIMARY KEY (item_name, user_id, tenant_id))',
        'CREATE INDEX idx_auth_assignment_user ON %1$s.auth_assignment (user_id, tenant_id)',
        'CREATE INDEX IDX_2EC0490E96133AFD ON %1$s.auth_assignment (item_name)',
        'ALTER TABLE %1$s.auth_assignment ADD CONSTRAINT FK_2EC0490E96133AFD FOREIGN KEY (item_name) REFERENCES %1$s.auth_item (name) ON DELETE CASCADE NOT DEFERRABLE',
        'ALTER TABLE %1$s.auth_item ADD CONSTRAINT FK_313DC5AADE72171 FOREIGN KEY (rule_name) REFERENCES %1$s.auth_rule (name) ON DELETE SET NULL NOT DEFERRABLE',
        'ALTER TABLE %1$s.auth_item_child ADD CONSTRAINT FK_1611424D3D8E604F FOREIGN KEY (parent) REFERENCES %1$s.auth_item (name) ON DELETE CASCADE NOT DEFERRABLE',
        'ALTER TABLE %1$s.auth_item_child ADD CONSTRAINT FK_1611424D22B35429 FOREIGN KEY (child) REFERENCES %1$s.auth_item (name) ON DELETE CASCADE NOT DEFERRABLE',
    ];

    /**
     * The record policies of the workspace's roles (App\Module\Access\Application\Policy\RecordPolicies),
     * next to the RBAC tables, as migration Version20261215180000 created them
     * and Version20261216140000 named them.
     */
    private const array POLICY_DDL = [
        'CREATE TABLE %1$s.auth_record_policy (role VARCHAR(64) NOT NULL, object VARCHAR(64) NOT NULL, action VARCHAR(16) NOT NULL, item_rule JSON DEFAULT NULL, fields JSON DEFAULT NULL, validation JSON DEFAULT NULL, presets JSON DEFAULT \'{}\' NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (role, object, action))',
        'CREATE INDEX idx_auth_record_policy_object ON %1$s.auth_record_policy (object, action)',
        // The roles that are not the members' (App\Module\Access\Contract\RoleAudience).
        'CREATE TABLE %1$s.auth_role_audience (role VARCHAR(64) NOT NULL, audience VARCHAR(16) NOT NULL, PRIMARY KEY (role))',
        'ALTER TABLE %1$s.auth_role_audience ADD CONSTRAINT fk_auth_role_audience_role FOREIGN KEY (role) REFERENCES %1$s.auth_item (name) ON DELETE CASCADE',
    ];

    /**
     * The portal's tables (App\Module\Portal, docs/portal.md), as migration Version20261224100000
     * created them: the objects whose records may sign in to a portal, their identities, the links
     * mailed to them. In the data schema, not in core: they go with the workspace when it is
     * deleted or reset, and no query can mix two workspaces' portal users.
     */
    private const array PORTAL_DDL = [
        'CREATE TABLE %1$s.portal_object (object VARCHAR(64) NOT NULL, email_field VARCHAR(64) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, default_role VARCHAR(64) DEFAULT NULL, signup_form VARCHAR(64) DEFAULT NULL, signup_role VARCHAR(64) DEFAULT NULL, signup_domains JSONB DEFAULT \'[]\' NOT NULL, PRIMARY KEY (object))',
        'CREATE TABLE %1$s.portal_identity (id UUID NOT NULL, email VARCHAR(180) NOT NULL, password_hash VARCHAR(255) DEFAULT NULL, active BOOLEAN DEFAULT TRUE NOT NULL, email_verified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, object VARCHAR(64) NOT NULL, record_id VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_login_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, password_change_required BOOLEAN DEFAULT FALSE NOT NULL, PRIMARY KEY (id))',
        'CREATE UNIQUE INDEX uniq_portal_identity_email ON %1$s.portal_identity (object, email)',
        'CREATE UNIQUE INDEX uniq_portal_identity_record ON %1$s.portal_identity (object, record_id)',
        'CREATE TABLE %1$s.portal_login_field (object VARCHAR(64) NOT NULL, field VARCHAR(64) NOT NULL, position INT NOT NULL, PRIMARY KEY (object, field))',
        'ALTER TABLE %1$s.portal_login_field ADD CONSTRAINT fk_portal_login_field_object FOREIGN KEY (object) REFERENCES %1$s.portal_object (object) ON UPDATE CASCADE ON DELETE CASCADE',
        'ALTER TABLE %1$s.portal_identity ADD CONSTRAINT fk_portal_identity_object FOREIGN KEY (object) REFERENCES %1$s.portal_object (object) ON UPDATE CASCADE ON DELETE CASCADE',
        'CREATE TABLE %1$s.portal_password_link (token_hash CHAR(64) NOT NULL, identity_id UUID NOT NULL, kind VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (token_hash))',
        'CREATE INDEX idx_portal_password_link_identity ON %1$s.portal_password_link (identity_id)',
        'ALTER TABLE %1$s.portal_password_link ADD CONSTRAINT fk_portal_password_link_identity FOREIGN KEY (identity_id) REFERENCES %1$s.portal_identity (id) ON DELETE CASCADE',
        'CREATE TABLE %1$s.portal_signup (id UUID NOT NULL, object VARCHAR(64) NOT NULL, email VARCHAR(180) NOT NULL, data JSONB NOT NULL, token_hash CHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))',
        'CREATE UNIQUE INDEX uniq_portal_signup_email ON %1$s.portal_signup (object, email)',
        'CREATE UNIQUE INDEX uniq_portal_signup_token ON %1$s.portal_signup (token_hash)',
        'ALTER TABLE %1$s.portal_signup ADD CONSTRAINT fk_portal_signup_object FOREIGN KEY (object) REFERENCES %1$s.portal_object (object) ON UPDATE CASCADE ON DELETE CASCADE',
    ];

    /**
     * The core tables a reset empties of the workspace's rows, children first (their foreign
     * keys cascade anyway). Not core.workspace_membership, core.workspace_domain,
     * core.package_source, core.workflow_usage, core.setting*, core.app_user_session,
     * core.system_admin_log, nor core.workspace_invitation and core.api_key, handled on their
     * own: see docs/internal/workspace-reset-plan.md. Nor core.oauth_*: the applications, and
     * what members allowed them, are the members' as their personal tokens are; nor
     * core.package_draft, the members' drafts, which may be installed again after a reset; nor
     * core.assistant_conversation, the members' conversations with the assistant, nor
     * core.assistant_usage, counted for the month as core.workflow_usage. A new table
     * holding a workspace's definitions or data belongs here.
     */
    private const array RESET_TABLES = [
        'metadata_navigation_hidden',
        'metadata_navigation_item',
        'metadata_navigation_section',
        'metadata_object_group_member',
        'metadata_object_group',
        'metadata_translation',
        'metadata_view',
        'metadata_form',
        'metadata_field',
        'metadata_object',
        'schema_change_log',
        'package_item',
        'package_installation',
        'workflow_run_step',
        'workflow_run',
        'workflow_webhook',
        'workflow_secret',
        'workflow_version',
        'workflow',
        'dashboard',
        'block',
        'block_layout',
        'personal_dashboard_share',
        'personal_dashboard',
        'record_activity',
        'record_import',
        'notification',
        'message_reaction',
        'message',
        'conversation_participant',
        'conversation',
        'file',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly WorkspaceRegistry $registry,
        private readonly ConnectionCurrentWorkspace $current,
        #[Target('record_files.storage')]
        private readonly FilesystemOperator $files,
        #[Autowire('%app.workspace.console_label%')]
        private readonly string $consoleLabel = 'console',
        private readonly ?Plans $plans = null,
        #[Target('workspace_branding.storage')]
        private readonly ?FilesystemOperator $branding = null,
        private readonly ?TransactionRunner $transactions = null,
        #[Target('rbac.cache')]
        private readonly ?CacheItemPoolInterface $rbacCache = null,
        /** @var iterable<ResetInterface> fedale/rbac-bundle's graphs and assignments held in memory */
        #[AutowireIterator(FedaleRbacBundle::MEMO_TAG)]
        private readonly iterable $rbacMemos = [],
    ) {
    }

    public function create(string $slug, string $name): Workspace
    {
        $this->assertSystem();
        if (1 !== preg_match(self::SLUG, $slug)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no workspace slug: lower case letters, digits and dashes, 63 at most.', $slug));
        }
        if (\in_array($slug, [...SystemConsole::RESERVED_SLUGS, $this->consoleLabel], true)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is reserved: choose another slug.', $slug));
        }
        if (null !== $this->registry->bySlug($slug)) {
            throw new \InvalidArgumentException(\sprintf('There is a workspace "%s" already.', $slug));
        }

        // Named after the id, not the slug, which may change: the random end of a UUID v7.
        $id = Uuid::v7()->toRfc4122();
        $dataSchema = 'data_'.substr(str_replace('-', '', $id), -12);

        $this->connection->transactional(function () use ($id, $slug, $name, $dataSchema): void {
            $this->connection->executeStatement(
                'INSERT INTO core.workspace (id, slug, name, data_schema) VALUES (?, ?, ?, ?)',
                [$id, $slug, $name, $dataSchema],
            );
            $this->connection->executeStatement('INSERT INTO core.metadata_state (workspace_id) VALUES (?)', [$id]);
            $this->createDataSchema($dataSchema);
        });

        return $this->registry->byId($id) ?? throw new \LogicException(\sprintf('Workspace "%s" was not created.', $slug));
    }

    public function rename(Workspace $workspace, string $name): void
    {
        $this->assertSystem();
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('A workspace\'s name has 1 to %d characters.', self::MAX_NAME_LENGTH));
        }
        $this->connection->executeStatement('UPDATE core.workspace SET name = ? WHERE id = ?', [$name, $workspace->id]);
    }

    /**
     * A suspended workspace answers 404 to every request, and its commands refuse to run; its data
     * stays as it is.
     */
    public function suspend(Workspace $workspace): void
    {
        $this->setStatus($workspace, 'suspended');
    }

    public function resume(Workspace $workspace): void
    {
        $this->setStatus($workspace, 'active');
    }

    public function assignPlan(Workspace $workspace, string $plan): void
    {
        $this->assertSystem();
        if (null === $this->plans?->get($plan)) {
            throw new \InvalidArgumentException(\sprintf('There is no plan "%s": %s.', $plan, implode(', ', array_keys($this->plans?->all() ?? []))));
        }
        $this->connection->executeStatement('UPDATE core.workspace SET plan = ? WHERE id = ?', [$plan, $workspace->id]);
    }

    /**
     * Drops the workspace's schema (its records, its roles) and deletes its rows of every core
     * table (the foreign keys to core.workspace cascade) and its settings (fedale/setting-bundle's,
     * keyed by its number, no foreign key), in one transaction; then the directories of its files in
     * the record_files and the workspace_branding storages, named after its id (the File module's
     * StorageKeys, FlysystemBrandingFiles), once nothing can roll the deletion back.
     */
    public function delete(Workspace $workspace): void
    {
        $this->assertSystem();
        $this->connection->transactional(function () use ($workspace): void {
            // The schema first: the record tables reference core.file, RESTRICT.
            $this->connection->executeStatement(\sprintf('DROP SCHEMA IF EXISTS %s CASCADE', $workspace->dataSchema));
            $this->connection->executeStatement('DELETE FROM core.setting_scoped WHERE tenant_id = ?', [$workspace->number]);
            $this->connection->executeStatement('DELETE FROM core.setting WHERE tenant_id = ?', [$workspace->number]);
            $this->connection->executeStatement('DELETE FROM core.workspace WHERE id = ?', [$workspace->id]);
        });
        // Inside a caller's transaction (the tests'), the rows are not gone yet: the bytes stay.
        if (!$this->connection->isTransactionActive()) {
            $this->files->deleteDirectory(strtolower($workspace->id));
            $this->branding?->deleteDirectory(strtolower($workspace->id));
        }
    }

    public function contents(Workspace $workspace): WorkspaceContents
    {
        $this->assertSystem();
        $count = fn (string $sql): int => $this->countOf($sql, [$workspace->id]);
        $schema = $this->connection->quoteSingleIdentifier($workspace->dataSchema);

        $records = 0;
        foreach ($this->connection->fetchFirstColumn('SELECT table_name FROM core.metadata_object WHERE workspace_id = ?', [$workspace->id]) as $table) {
            // An object whose table is not there (never built, or dropped by hand) holds nothing.
            if (\is_string($table) && null !== $this->connection->fetchOne('SELECT to_regclass(?)', [$workspace->dataSchema.'.'.$table])) {
                $records += $this->countOf(\sprintf('SELECT count(*) FROM %s.%s', $schema, $this->connection->quoteSingleIdentifier($table)));
            }
        }

        return new WorkspaceContents(
            objects: $count('SELECT count(*) FROM core.metadata_object WHERE workspace_id = ?'),
            records: $records,
            forms: $count('SELECT count(*) FROM core.metadata_form WHERE workspace_id = ?'),
            views: $count('SELECT count(*) FROM core.metadata_view WHERE workspace_id = ?'),
            roles: $this->countOf(\sprintf("SELECT count(*) FROM %s.auth_item WHERE type = 'role'", $schema)),
            workflows: $count('SELECT count(*) FROM core.workflow WHERE workspace_id = ?'),
            packages: $count('SELECT count(*) FROM core.package_installation WHERE workspace_id = ?'),
            files: $count('SELECT count(*) FROM core.file WHERE workspace_id = ?'),
            apiKeys: $count('SELECT count(*) FROM core.api_key WHERE workspace_id = ? AND owner IS NULL AND revoked_at IS NULL'),
        );
    }

    /**
     * Drops the data schema and creates it again as create() does, then deletes the workspace's
     * rows of RESET_TABLES, its API keys (not the personal tokens) and the roles its pending
     * invitations carry, in one transaction (the caller's, if open) that holds the workspace's row
     * locked: two resets wait for each other. Once it is committed, the directory of its files in
     * the record_files storage and fedale/rbac-bundle's cache of its roles go. The metadata cache
     * needs nothing: the triggers of the core.metadata_* tables bump core.metadata_state.
     */
    public function reset(Workspace $workspace): void
    {
        $this->assertSystem();
        $rules = [];
        $this->connection->transactional(function () use ($workspace, &$rules): void {
            $this->connection->executeStatement('SELECT 1 FROM core.workspace WHERE id = ? FOR UPDATE', [$workspace->id]);
            // Their cached rules go once committed: read before the schema is dropped.
            $rules = $this->connection->fetchFirstColumn(\sprintf('SELECT name FROM %s.auth_rule', $workspace->dataSchema));
            // The schema first: the record tables reference core.file, RESTRICT.
            $this->connection->executeStatement(\sprintf('DROP SCHEMA IF EXISTS %s CASCADE', $workspace->dataSchema));
            $this->createDataSchema($workspace->dataSchema);
            foreach (self::RESET_TABLES as $table) {
                $this->connection->executeStatement(\sprintf('DELETE FROM core.%s WHERE workspace_id = ?', $table), [$workspace->id]);
            }
            $this->connection->executeStatement('DELETE FROM core.api_key WHERE workspace_id = ? AND owner IS NULL', [$workspace->id]);
            $this->connection->executeStatement("UPDATE core.workspace_invitation SET roles = '[]' WHERE workspace_id = ? AND accepted_at IS NULL", [$workspace->id]);
        });
        // Now, for the caller's access:sync in the same transaction to see the empty tables.
        $this->forgetRoles($workspace, $rules);

        $forget = function (bool $committed) use ($workspace, $rules): void {
            if (!$committed) {
                return;
            }
            $this->files->deleteDirectory(strtolower($workspace->id));
            // Again: another process may have cached the old roles until the commit.
            $this->forgetRoles($workspace, $rules);
        };
        // Inside a caller's transaction, the bytes stay until it commits, and stay if it rolls back.
        null === $this->transactions ? $forget(true) : $this->transactions->whenDone($forget);
    }

    public function overview(): array
    {
        /** @var array<string, int|string> $members */
        $members = $this->connection->fetchAllKeyValue('SELECT workspace_id, count(*) FROM core.workspace_membership GROUP BY workspace_id');
        // As the system: every workspace's rows.
        /** @var array<string, int|string> $objects */
        $objects = $this->connection->fetchAllKeyValue('SELECT workspace_id, count(*) FROM core.metadata_object GROUP BY workspace_id');

        return array_map(static fn (Workspace $workspace): array => [
            'workspace' => $workspace,
            'members' => (int) ($members[$workspace->id] ?? 0),
            'objects' => (int) ($objects[$workspace->id] ?? 0),
        ], $this->registry->all());
    }

    /**
     * @param list<mixed> $params
     */
    private function countOf(string $sql, array $params = []): int
    {
        $count = $this->connection->fetchOne($sql, $params);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * fedale/rbac-bundle's cache of the workspace's graph and rules, and what it holds in memory.
     *
     * @param list<mixed> $rules the names of its rules
     */
    private function forgetRoles(Workspace $workspace, array $rules): void
    {
        $this->rbacCache?->deleteItems([
            CacheKeys::items($workspace->id),
            ...array_map(static fn (mixed $rule): string => CacheKeys::rule(\is_scalar($rule) ? (string) $rule : '', $workspace->id), $rules),
        ]);
        foreach ($this->rbacMemos as $memo) {
            $memo->reset();
        }
    }

    private function createDataSchema(string $dataSchema): void
    {
        $this->connection->executeStatement(\sprintf('CREATE SCHEMA %s', $dataSchema));
        foreach ([...self::RBAC_DDL, ...self::POLICY_DDL, ...self::PORTAL_DDL] as $statement) {
            $this->connection->executeStatement(\sprintf($statement, $dataSchema));
        }
    }

    private function setStatus(Workspace $workspace, string $status): void
    {
        $this->assertSystem();
        $this->connection->executeStatement('UPDATE core.workspace SET status = ? WHERE id = ?', [$status, $workspace->id]);
    }

    private function assertSystem(): void
    {
        if ($this->current->isSelected()) {
            throw new \LogicException('Workspaces are managed in the system session: leave the current workspace first.');
        }
    }
}
