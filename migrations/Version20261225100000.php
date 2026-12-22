<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One portal per portal object (phase 0b of docs/internal/portal-plan.md), in every workspace's
 * data schema: an email unique per object instead of across the workspace, the flag of a
 * password an admin gave (changed at the first sign-in), and the login fields of each portal
 * object. WorkspaceProvisioner creates the same in a new workspace's schema.
 *
 * The code and this migration go together.
 */
final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One portal per portal object: emails unique per object, login fields, a password to change.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'DROP INDEX %1$s.uniq_portal_identity_email',
            'CREATE UNIQUE INDEX uniq_portal_identity_email ON %1$s.portal_identity (object, email)',
            'ALTER TABLE %1$s.portal_identity ADD password_change_required BOOLEAN DEFAULT FALSE NOT NULL',
            'CREATE TABLE %1$s.portal_login_field (object VARCHAR(64) NOT NULL, field VARCHAR(64) NOT NULL, position INT NOT NULL, PRIMARY KEY (object, field))',
            'ALTER TABLE %1$s.portal_login_field ADD CONSTRAINT fk_portal_login_field_object FOREIGN KEY (object) REFERENCES %1$s.portal_object (object) ON UPDATE CASCADE ON DELETE CASCADE',
        ]));
    }

    public function down(Schema $schema): void
    {
        // Back to one email per workspace: fails while two objects' identities share one.
        $this->addSql(self::eachWorkspace([
            'DROP TABLE %1$s.portal_login_field',
            'ALTER TABLE %1$s.portal_identity DROP password_change_required',
            'DROP INDEX %1$s.uniq_portal_identity_email',
            'CREATE UNIQUE INDEX uniq_portal_identity_email ON %1$s.portal_identity (email)',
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
