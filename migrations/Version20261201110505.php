<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The formats an account chooses (docs/settings.md): time zone, date, time, number, first day of
 * the week; null: inherited from the workspace or the system.
 */
final class Version20261201110505 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The formats of the user profile';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user_profile ADD timezone VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user_profile ADD date_format VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user_profile ADD time_format VARCHAR(8) DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user_profile ADD number_format VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user_profile ADD week_start VARCHAR(10) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user_profile DROP timezone');
        $this->addSql('ALTER TABLE core.app_user_profile DROP date_format');
        $this->addSql('ALTER TABLE core.app_user_profile DROP time_format');
        $this->addSql('ALTER TABLE core.app_user_profile DROP number_format');
        $this->addSql('ALTER TABLE core.app_user_profile DROP week_start');
    }
}
