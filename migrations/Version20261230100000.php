<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A portal's application kept to some of its portal roles (docs/api.md#portal-applications): only
 * the people holding one of them allow it and use it. Empty, the default: every person of the
 * portal, as before.
 *
 * The code and this migration go together.
 */
final class Version20261230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The portal roles a portal application is kept to.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE core.oauth_client ADD portal_roles JSONB NOT NULL DEFAULT '[]'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.oauth_client DROP portal_roles');
    }
}
