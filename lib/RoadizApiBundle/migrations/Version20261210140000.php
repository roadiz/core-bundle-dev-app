<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added api_inbox_entries table (generic inbox, at most one open entry per user, type and source)';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_inbox_entries (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, type VARCHAR(64) NOT NULL, source_class VARCHAR(255) NOT NULL, source_id VARCHAR(36) NOT NULL, count INT DEFAULT NULL, priority VARCHAR(8) DEFAULT \'normal\' NOT NULL, is_open TINYINT(1) DEFAULT NULL, raised_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, resolved_at DATETIME DEFAULT NULL, read_at DATETIME DEFAULT NULL, archived_at DATETIME DEFAULT NULL, INDEX idx_api_inbox_entries_unread (user_id, archived_at, read_at), INDEX idx_api_inbox_entries_source (source_class, source_id), UNIQUE INDEX uniq_api_inbox_entries_open (user_id, type, source_class, source_id, is_open), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE api_inbox_entries ADD CONSTRAINT FK_B0A100B6A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_inbox_entries DROP FOREIGN KEY FK_B0A100B6A76ED395');
        $this->addSql('DROP TABLE api_inbox_entries');
    }
}
