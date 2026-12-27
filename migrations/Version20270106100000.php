<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 2 of docs/internal/sample-data-plan.md: which records of a workspace are the samples of an
 * installed package, by object and key. Null: none were loaded.
 */
final class Version20270106100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sample records of the installed packages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.package_installation ADD samples JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.package_installation DROP samples');
    }
}
