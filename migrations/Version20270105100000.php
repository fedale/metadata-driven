<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 6 of docs/internal/dashboards-plan.md: whom a member shares a dashboard of their own with, one
 * row for each member or role. A row goes with the dashboard, and with the membership of the member.
 */
final class Version20270105100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    public function getDescription(): string
    {
        return 'Sharing of the personal dashboards';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE core.personal_dashboard_share (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                dashboard_id UUID NOT NULL,
                user_id UUID DEFAULT NULL,
                role VARCHAR(255) DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_personal_dashboard_share_with CHECK (num_nonnulls(user_id, role) = 1)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_personal_dashboard_share_user ON core.personal_dashboard_share (dashboard_id, user_id) WHERE user_id IS NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_personal_dashboard_share_role ON core.personal_dashboard_share (dashboard_id, role) WHERE role IS NOT NULL');
        $this->addSql('CREATE INDEX idx_personal_dashboard_share_member ON core.personal_dashboard_share (workspace_id, user_id)');
        $this->addSql('ALTER TABLE core.personal_dashboard_share ADD CONSTRAINT fk_personal_dashboard_share_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.personal_dashboard_share ADD CONSTRAINT fk_personal_dashboard_share_dashboard FOREIGN KEY (dashboard_id) REFERENCES core.personal_dashboard (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE core.personal_dashboard_share ADD CONSTRAINT fk_personal_dashboard_share_member FOREIGN KEY (workspace_id, user_id) REFERENCES core.workspace_membership (workspace_id, user_id) ON DELETE CASCADE');
        $this->addSql('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.personal_dashboard_share FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()');
        $this->addSql('ALTER TABLE core.personal_dashboard_share ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE core.personal_dashboard_share FORCE ROW LEVEL SECURITY');
        $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.personal_dashboard_share USING (%1$s) WITH CHECK (%1$s)', self::CONDITION));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.personal_dashboard_share');
    }
}
