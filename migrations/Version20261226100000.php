<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Roles for the portals' people (phase 1 of docs/internal/portal-plan.md), in every workspace's
 * data schema: the audience of the roles that are not the members' (App\Module\Access\Contract\RoleAudience),
 * and the role a portal object's new accesses are given. WorkspaceProvisioner creates the same in
 * a new workspace's schema.
 *
 * The code and this migration go together.
 */
final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Portal roles: the audience of a role, and a portal object\'s default role.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'CREATE TABLE %1$s.auth_role_audience (role VARCHAR(64) NOT NULL, audience VARCHAR(16) NOT NULL, PRIMARY KEY (role))',
            'ALTER TABLE %1$s.auth_role_audience ADD CONSTRAINT fk_auth_role_audience_role FOREIGN KEY (role) REFERENCES %1$s.auth_item (name) ON DELETE CASCADE',
            'ALTER TABLE %1$s.portal_object ADD default_role VARCHAR(64) DEFAULT NULL',
        ]));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(self::eachWorkspace([
            'ALTER TABLE %1$s.portal_object DROP default_role',
            'DROP TABLE %1$s.auth_role_audience',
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
