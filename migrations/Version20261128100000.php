<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One session per account (SECURITY_SINGLE_SESSION, docs/access.md): the stamp of the user's current
 * session, compared on every request and signed into the "keep me signed in" cookie, and until when
 * that session may still be in use (signing in elsewhere before then asks for a confirmation).
 */
final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The stamp of a user\'s current session, and until when it may be in use';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user ADD session_stamp VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE core.app_user ADD session_active_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user DROP session_stamp');
        $this->addSql('ALTER TABLE core.app_user DROP session_active_until');
    }
}
