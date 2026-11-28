<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Persistent "keep me signed in" tokens (security.yaml, remember_me.token_provider): one row per
 * cookie, the table of Symfony's DoctrineTokenProvider, in core like the other tables of the
 * accounts. Its queries name it without a schema: every session's search_path starts with core.
 *
 * The signed cookies of before no longer sign in: their owners sign in again once.
 */
final class Version20261128120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persistent remember-me tokens (core.rememberme_token)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE core.rememberme_token (series VARCHAR(88) NOT NULL, value VARCHAR(88) NOT NULL, lastUsed TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, class VARCHAR(100) DEFAULT '' NOT NULL, username VARCHAR(200) NOT NULL, PRIMARY KEY (series))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core.rememberme_token');
    }
}
