<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * When an account's address was proved: the first time its owner followed a link mailed to it
 * (an invitation, the welcome link, a reset). OpenID Connect's email_verified reads it.
 * Version20261231110000 counts the resets only: the other links are shown to an admin too.
 *
 * The accounts that already did are found from what the tables kept: the invitations accepted
 * for their address, and the password links used. The others stay unverified until they follow
 * one: an account made with a password typed by an admin, or at the console, proved nothing.
 *
 * The code and this migration go together.
 */
final class Version20261231100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'When an account\'s email address was verified.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user ADD email_verified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE core.app_user u SET email_verified_at = proved.at
            FROM (
                SELECT user_id, MIN(at) AS at FROM (
                    SELECT user_id, used_at AS at FROM core.app_user_password_reset WHERE used_at IS NOT NULL
                    UNION ALL
                    SELECT a.id, i.accepted_at FROM core.workspace_invitation i
                        JOIN core.app_user a ON LOWER(a.email) = LOWER(i.email)
                        WHERE i.accepted_at IS NOT NULL
                ) links
                GROUP BY user_id
            ) proved
            WHERE proved.user_id = u.id
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user DROP email_verified_at');
    }
}
