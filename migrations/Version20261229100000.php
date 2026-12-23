<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * OpenID Connect (phase 4 of docs/internal/portal-plan.md): the nonce an application sent with its
 * authorization request, kept with the code it got, and put in the ID token the code is exchanged
 * for.
 *
 * The code and this migration go together.
 */
final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'OpenID Connect: the nonce of an authorization code.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.oauth_auth_code ADD nonce VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.oauth_auth_code DROP nonce');
    }
}
