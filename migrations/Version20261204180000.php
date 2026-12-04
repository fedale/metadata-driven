<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 1 of docs/internal/field-permissions-plan.md: a field restricted for reading or writing
 * beyond its object's rights.
 */
final class Version20261204180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A field\'s restriction: who may read or write it beyond its object\'s rights';
    }

    public function up(Schema $schema): void
    {
        // "write" or "read" (FieldRestriction); null: the field follows its object's rights.
        $this->addSql('ALTER TABLE core.metadata_field ADD restriction VARCHAR(10) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.metadata_field DROP restriction');
    }
}
