<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 4 of docs/internal/messaging-plan.md: a personal token opens its member's messages only when
 * they chose so. Those made before were not asked: they don't.
 */
final class Version20270111100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Whether a personal API token opens the messages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.api_key ADD messages BOOLEAN DEFAULT FALSE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.api_key DROP messages');
    }
}
