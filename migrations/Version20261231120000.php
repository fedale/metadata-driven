<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A member's change of email, pending until the link mailed to the new address is followed: one
 * at a time per account, the token's SHA-256 only (the token is in the link). Global as the
 * accounts are, kept out of the ORM mapping (doctrine.dbal.schema_filter).
 *
 * The code and this migration go together.
 */
final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A member\'s pending change of email.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE core.app_user_email_change (
            id UUID NOT NULL,
            user_id UUID NOT NULL,
            new_email VARCHAR(180) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            PRIMARY KEY (id),
            CONSTRAINT fk_app_user_email_change_user FOREIGN KEY (user_id) REFERENCES core.app_user (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX uniq_app_user_email_change_token ON core.app_user_email_change (token_hash)');
        $this->addSql('CREATE INDEX idx_app_user_email_change_user ON core.app_user_email_change (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.app_user_email_change');
    }
}
