<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Accounts created by an admin (docs/internal/user-creation-plan.md, phase 1): the flag of a
 * password the account must change, and the kind of a password link, a reset or the welcome link
 * of a new account.
 */
final class Version20261219120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The password an account must change, and the welcome links among the password links';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user ADD password_change_required BOOLEAN DEFAULT false NOT NULL');
        $this->addSql("ALTER TABLE core.app_user_password_reset ADD kind VARCHAR(10) DEFAULT 'reset' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user_password_reset DROP kind');
        $this->addSql('ALTER TABLE core.app_user DROP password_change_required');
    }
}
