<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A portal sign-up keeps no password while it waits (docs/internal/portal-plan.md, "Phase 3 as
 * delivered"): it is chosen on the confirmation's page, by whoever holds the mailbox. In every
 * workspace's data schema; WorkspaceProvisioner creates portal_signup without it.
 *
 * The code and this migration go together. Down adds the column back empty: the sign-ups waiting
 * are deleted, they would have no password to take.
 */
final class Version20261228110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Portal sign-up: no password kept while it waits for confirmation.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'ALTER TABLE %1$s.portal_signup DROP password_hash',
        ]));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'DELETE FROM %1$s.portal_signup',
            'ALTER TABLE %1$s.portal_signup ADD password_hash VARCHAR(255) NOT NULL',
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
