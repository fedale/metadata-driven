<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270103100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Dashboards in the sections of the navigation';
    }

    public function up(Schema $schema): void
    {
        // As the other three targets (Version20261204140000): once in the whole navigation, gone
        // with the dashboard.
        $this->addSql('ALTER TABLE core.metadata_navigation_item ADD dashboard_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE core.metadata_navigation_item DROP CONSTRAINT chk_metadata_navigation_item_target');
        $this->addSql('ALTER TABLE core.metadata_navigation_item ADD CONSTRAINT chk_metadata_navigation_item_target CHECK (num_nonnulls(object_id, form_id, view_id, dashboard_id) = 1)');
        $this->addSql('CREATE UNIQUE INDEX uniq_metadata_navigation_item_dashboard ON core.metadata_navigation_item (dashboard_id) WHERE dashboard_id IS NOT NULL');
        $this->addSql('ALTER TABLE core.metadata_navigation_item ADD CONSTRAINT fk_metadata_navigation_item_dashboard FOREIGN KEY (dashboard_id) REFERENCES core.dashboard (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM core.metadata_navigation_item WHERE dashboard_id IS NOT NULL');
        $this->addSql('ALTER TABLE core.metadata_navigation_item DROP CONSTRAINT chk_metadata_navigation_item_target');
        $this->addSql('ALTER TABLE core.metadata_navigation_item DROP dashboard_id');
        $this->addSql('ALTER TABLE core.metadata_navigation_item ADD CONSTRAINT chk_metadata_navigation_item_target CHECK (num_nonnulls(object_id, form_id, view_id) = 1)');
    }
}
