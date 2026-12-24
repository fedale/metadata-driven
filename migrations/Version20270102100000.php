<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The accounts' passkeys (docs/access.md, "Passkeys"): the public key and what verifying a sign-in
 * needs, as the WebAuthn library writes it. Global as the accounts are, kept out of the ORM mapping
 * (doctrine.dbal.schema_filter).
 */
final class Version20270102100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The accounts\' passkeys.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE core.app_user_passkey (
            id UUID NOT NULL,
            user_id UUID NOT NULL,
            credential_id TEXT NOT NULL,
            credential JSONB NOT NULL,
            name VARCHAR(100) NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            last_used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            PRIMARY KEY (id),
            CONSTRAINT fk_app_user_passkey_user FOREIGN KEY (user_id) REFERENCES core.app_user (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX uniq_app_user_passkey_credential ON core.app_user_passkey (credential_id)');
        $this->addSql('CREATE INDEX idx_app_user_passkey_user ON core.app_user_passkey (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.app_user_passkey');
    }
}
