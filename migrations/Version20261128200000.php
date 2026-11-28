<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Two-factor authentication (docs/access.md, "Two-factor authentication"): the account's TOTP key,
 * encrypted with SECURITY_TOTP_KEY (null: 2FA off), the version of its trusted devices (raised to
 * forget them all), and its backup codes, kept as SHA-256 hashes, each usable once.
 */
final class Version20261128200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Two-factor authentication: the TOTP key, the trusted devices\' version, the backup codes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user ADD totp_secret TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user ADD totp_enabled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user ADD trusted_device_version INT DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TABLE core.user_backup_code (user_id UUID NOT NULL, code_hash CHAR(64) NOT NULL, PRIMARY KEY (user_id, code_hash))');
        $this->addSql('ALTER TABLE core.user_backup_code ADD CONSTRAINT fk_user_backup_code_user FOREIGN KEY (user_id) REFERENCES core.app_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.user_backup_code');
        $this->addSql('ALTER TABLE core.app_user DROP totp_secret');
        $this->addSql('ALTER TABLE core.app_user DROP totp_enabled_at');
        $this->addSql('ALTER TABLE core.app_user DROP trusted_device_version');
    }
}
