<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 6 of docs/internal/dashboards-plan.md: the dashboards a member makes for themselves, apart
 * from the workspace's (core.dashboard). They go with the membership: whoever leaves the workspace,
 * or deletes their account, leaves none.
 */
final class Version20270104100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'Personal dashboards';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE core.personal_dashboard (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                user_id UUID NOT NULL,
                source TEXT NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_personal_dashboard_member ON core.personal_dashboard (workspace_id, user_id)');
        $this->addSql('ALTER TABLE core.personal_dashboard ADD CONSTRAINT fk_personal_dashboard_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.personal_dashboard ADD CONSTRAINT fk_personal_dashboard_member FOREIGN KEY (workspace_id, user_id) REFERENCES core.workspace_membership (workspace_id, user_id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.personal_dashboard FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.personal_dashboard ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.personal_dashboard FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.personal_dashboard USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.personal_dashboard');
    }
}
