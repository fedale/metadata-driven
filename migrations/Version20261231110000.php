<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A member's verified address counted only from the links that were mailed alone: the resets.
 * An invitation's link and the welcome link are shown to the admin who made them too, so
 * following one proved nothing; Version20261231100000 counted them, this computes it again.
 *
 * The code and this migration go together.
 */
final class Version20261231110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A member\'s verified address counted from password resets only.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE core.app_user u SET email_verified_at = (
                SELECT MIN(r.used_at) FROM core.app_user_password_reset r
                WHERE r.user_id = u.id AND r.kind = 'reset' AND r.used_at IS NOT NULL
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        // What the first count said is not kept: the stricter one stays.
    }
}
