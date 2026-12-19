<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The roles an invitation gives on its acceptance (docs/internal/user-creation-plan.md, phase 3):
 * kept with it, so that nothing is assigned to the email before, and nothing is left behind by an
 * invitation revoked or expired.
 */
final class Version20261219140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The roles an invitation gives on its acceptance';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE core.workspace_invitation ADD roles JSONB DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.workspace_invitation DROP roles');
    }
}
