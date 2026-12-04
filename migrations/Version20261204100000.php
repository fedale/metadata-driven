<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 1 of docs/internal/app-package-plan.md: a package's roles are its items.
 */
final class Version20261204100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A package item may be a role, recorded by its name';
    }

    public function up(Schema $schema): void
    {
        // The RBAC keys a role by its name: no UUID to record. Every UUID recorded so far reads
        // back as the same text.
        $this->addSql('ALTER TABLE core.package_item ALTER COLUMN local_id TYPE VARCHAR(200)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM core.package_item WHERE kind = 'role'");
        $this->addSql('ALTER TABLE core.package_item ALTER COLUMN local_id TYPE UUID USING local_id::uuid');
    }
}
