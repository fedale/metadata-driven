<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Applications for the portals' people (phase 2 of docs/internal/portal-plan.md): an application
 * registered for one portal object signs its people in through that portal, never a member; and
 * one marked as the workspace's own skips the consent page.
 *
 * portal_object names an object of the workspace's data schema, by name: no foreign key can reach
 * it from core. The Api module follows a portal object renamed (PortalObjectRenamed).
 */
final class Version20261227100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Portal applications: the portal object of an OAuth client, and whether it is first-party.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.oauth_client ADD portal_object VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE core.oauth_client ADD first_party BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.oauth_client DROP first_party');
        $this->addSql('ALTER TABLE core.oauth_client DROP portal_object');
    }
}
