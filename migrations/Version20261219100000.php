<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tables of an account carry the prefix of core.app_user, as core.app_user_profile does
 * (Version20261103090000): core.user_session, core.user_backup_code and core.password_reset are
 * renamed, with their keys and indexes.
 */
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename core.user_session, core.user_backup_code and core.password_reset to core.app_user_session, core.app_user_backup_code and core.app_user_password_reset, in line with core.app_user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.user_session RENAME TO app_user_session');
        $this->addSql('ALTER INDEX core.user_session_pkey RENAME TO app_user_session_pkey');
        $this->addSql('ALTER INDEX core.idx_user_session_user RENAME TO idx_app_user_session_user');
        $this->addSql('ALTER INDEX core.uniq_user_session_series RENAME TO uniq_app_user_session_series');
        $this->addSql('ALTER TABLE core.app_user_session RENAME CONSTRAINT fk_user_session_user TO fk_app_user_session_user');
        $this->addSql('ALTER TABLE core.app_user_session RENAME CONSTRAINT fk_user_session_workspace TO fk_app_user_session_workspace');

        $this->addSql('ALTER TABLE core.user_backup_code RENAME TO app_user_backup_code');
        $this->addSql('ALTER INDEX core.user_backup_code_pkey RENAME TO app_user_backup_code_pkey');
        $this->addSql('ALTER TABLE core.app_user_backup_code RENAME CONSTRAINT fk_user_backup_code_user TO fk_app_user_backup_code_user');

        $this->addSql('ALTER TABLE core.password_reset RENAME TO app_user_password_reset');
        $this->addSql('ALTER INDEX core.password_reset_pkey RENAME TO app_user_password_reset_pkey');
        $this->addSql('ALTER INDEX core.uniq_password_reset_token RENAME TO uniq_app_user_password_reset_token');
        $this->addSql('ALTER INDEX core.idx_password_reset_user RENAME TO idx_app_user_password_reset_user');
        $this->addSql('ALTER TABLE core.app_user_password_reset RENAME CONSTRAINT fk_password_reset_user TO fk_app_user_password_reset_user');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user_password_reset RENAME CONSTRAINT fk_app_user_password_reset_user TO fk_password_reset_user');
        $this->addSql('ALTER INDEX core.idx_app_user_password_reset_user RENAME TO idx_password_reset_user');
        $this->addSql('ALTER INDEX core.uniq_app_user_password_reset_token RENAME TO uniq_password_reset_token');
        $this->addSql('ALTER INDEX core.app_user_password_reset_pkey RENAME TO password_reset_pkey');
        $this->addSql('ALTER TABLE core.app_user_password_reset RENAME TO password_reset');

        $this->addSql('ALTER TABLE core.app_user_backup_code RENAME CONSTRAINT fk_app_user_backup_code_user TO fk_user_backup_code_user');
        $this->addSql('ALTER INDEX core.app_user_backup_code_pkey RENAME TO user_backup_code_pkey');
        $this->addSql('ALTER TABLE core.app_user_backup_code RENAME TO user_backup_code');

        $this->addSql('ALTER TABLE core.app_user_session RENAME CONSTRAINT fk_app_user_session_workspace TO fk_user_session_workspace');
        $this->addSql('ALTER TABLE core.app_user_session RENAME CONSTRAINT fk_app_user_session_user TO fk_user_session_user');
        $this->addSql('ALTER INDEX core.uniq_app_user_session_series RENAME TO uniq_user_session_series');
        $this->addSql('ALTER INDEX core.idx_app_user_session_user RENAME TO idx_user_session_user');
        $this->addSql('ALTER INDEX core.app_user_session_pkey RENAME TO user_session_pkey');
        $this->addSql('ALTER TABLE core.app_user_session RENAME TO user_session');
    }
}
