<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The PHP sessions in the application's database, when SESSION_DSN=postgres (SessionHandlerFactory):
 * the table of Symfony's PdoSessionHandler, its columns as it writes them, sess_lifetime holding
 * when a session expires. Empty while the sessions are kept elsewhere.
 */
final class Version20261128160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The PHP sessions, when kept in the database (core.session)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE core.session (sess_id VARCHAR(128) NOT NULL, sess_data BYTEA NOT NULL, sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL, PRIMARY KEY (sess_id))');
        $this->addSql('CREATE INDEX idx_session_lifetime ON core.session (sess_lifetime)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.session');
    }
}
