<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The profile photo (docs/access.md, "My account"): the version of the photo of each account, which
 * its URL names; its pictures are in the account_photos storage (AccountPhotos).
 */
final class Version20261128180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The version of the profile photo of the accounts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user_profile ADD photo VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.app_user_profile DROP photo');
    }
}
