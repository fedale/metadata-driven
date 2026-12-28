<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 6 of docs/internal/messaging-plan.md: a message a workflow sent in a member's name says so.
 */
final class Version20270112100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The workflow a message was sent by';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.message ADD workflow VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core.message DROP workflow');
    }
}
