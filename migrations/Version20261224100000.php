<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The portal's tables (docs/portal.md, phase 0 of docs/internal/portal-plan.md) in every
 * workspace's data schema, next to its roles: the objects whose records may sign in to a portal,
 * the identities that sign in, and the links mailed to them (invitation, reset, verification).
 * WorkspaceProvisioner creates the same tables in a new workspace's schema.
 *
 * The code and this migration go together.
 */
final class Version20261224100000 extends AbstractMigration
{
    /** The tables, in the schema %1$s, as WorkspaceProvisioner::PORTAL_DDL has them today. */
    private const array PORTAL_DDL = [
        'CREATE TABLE %1$s.portal_object (object VARCHAR(64) NOT NULL, email_field VARCHAR(64) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (object))',
        'CREATE TABLE %1$s.portal_identity (id UUID NOT NULL, email VARCHAR(180) NOT NULL, password_hash VARCHAR(255) DEFAULT NULL, active BOOLEAN DEFAULT TRUE NOT NULL, email_verified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, object VARCHAR(64) NOT NULL, record_id VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_login_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))',
        'CREATE UNIQUE INDEX uniq_portal_identity_email ON %1$s.portal_identity (email)',
        'CREATE UNIQUE INDEX uniq_portal_identity_record ON %1$s.portal_identity (object, record_id)',
        'ALTER TABLE %1$s.portal_identity ADD CONSTRAINT fk_portal_identity_object FOREIGN KEY (object) REFERENCES %1$s.portal_object (object) ON UPDATE CASCADE ON DELETE CASCADE',
        'CREATE TABLE %1$s.portal_password_link (token_hash CHAR(64) NOT NULL, identity_id UUID NOT NULL, kind VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (token_hash))',
        'CREATE INDEX idx_portal_password_link_identity ON %1$s.portal_password_link (identity_id)',
        'ALTER TABLE %1$s.portal_password_link ADD CONSTRAINT fk_portal_password_link_identity FOREIGN KEY (identity_id) REFERENCES %1$s.portal_identity (id) ON DELETE CASCADE',
    ];

    public function getDescription(): string
    {
        return 'The portal\'s tables in every workspace\'s data schema.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace(self::PORTAL_DDL));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'DROP TABLE %1$s.portal_password_link',
            'DROP TABLE %1$s.portal_identity',
            'DROP TABLE %1$s.portal_object',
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
            static fn (string $statement): string => \sprintf("EXECUTE format('%s', target);", str_replace('%1$s', '%1$I', $statement)),
            $statements,
        );

        return "DO $$ DECLARE target TEXT; BEGIN\n    FOR target IN SELECT data_schema FROM core.workspace LOOP\n        "
            .implode("\n        ", $executes)
            ."\n    END LOOP;\nEND $$";
    }
}
