<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Self-registration to the portals (phase 3 of docs/internal/portal-plan.md), in every
 * workspace's data schema: a portal object's sign-up (its form, the role it gives, the email
 * domains it takes), and the sign-ups waiting for their address to be confirmed.
 * WorkspaceProvisioner creates the same in a new workspace's schema.
 *
 * The code and this migration go together.
 */
final class Version20261228100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Portal sign-up: a portal object\'s sign-up settings, and the sign-ups waiting for confirmation.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'ALTER TABLE %1$s.portal_object ADD signup_form VARCHAR(64) DEFAULT NULL',
            'ALTER TABLE %1$s.portal_object ADD signup_role VARCHAR(64) DEFAULT NULL',
            'ALTER TABLE %1$s.portal_object ADD signup_domains JSONB DEFAULT \'[]\' NOT NULL',
            'CREATE TABLE %1$s.portal_signup (id UUID NOT NULL, object VARCHAR(64) NOT NULL, email VARCHAR(180) NOT NULL, password_hash VARCHAR(255) NOT NULL, data JSONB NOT NULL, token_hash CHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))',
            'CREATE UNIQUE INDEX uniq_portal_signup_email ON %1$s.portal_signup (object, email)',
            'CREATE UNIQUE INDEX uniq_portal_signup_token ON %1$s.portal_signup (token_hash)',
            'ALTER TABLE %1$s.portal_signup ADD CONSTRAINT fk_portal_signup_object FOREIGN KEY (object) REFERENCES %1$s.portal_object (object) ON UPDATE CASCADE ON DELETE CASCADE',
        ]));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'DROP TABLE %1$s.portal_signup',
            'ALTER TABLE %1$s.portal_object DROP signup_domains',
            'ALTER TABLE %1$s.portal_object DROP signup_role',
            'ALTER TABLE %1$s.portal_object DROP signup_form',
        ]));
    }

    /**
     * The statements run in every workspace's data schema, as the database lists them when the
     * migration runs (not when it is planned): the schema is %1$s in each, quoted by format().
     *
     * @param list<string> $statements
     */
    private static function eachWorkspace(array $statements): string
    {
        $executes = array_map(
            // format() takes a quote doubled inside its literal: the DEFAULT '[]' of a statement.
            static fn (string $statement): string => \sprintf("EXECUTE format('%s', target);", str_replace(['%1$s', "'"], ['%1$I', "''"], $statement)),
            $statements,
        );

        return "DO $$ DECLARE target TEXT; BEGIN\n    FOR target IN SELECT data_schema FROM core.workspace LOOP\n        "
            .implode("\n        ", $executes)
            ."\n    END LOOP;\nEND $$";
    }
}
