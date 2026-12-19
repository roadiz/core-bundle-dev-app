<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added api_views table for saved views of administration listings';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_views (id INT AUTO_INCREMENT NOT NULL, owner_id INT DEFAULT NULL, name VARCHAR(255) NOT NULL, description LONGTEXT DEFAULT NULL, resource_class VARCHAR(255) NOT NULL, operation VARCHAR(64) DEFAULT NULL, filters JSON NOT NULL, display JSON DEFAULT NULL, shared TINYINT(1) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX IDX_3565C8577E3C61F9 (owner_id), INDEX idx_api_views_resource (resource_class, operation), INDEX idx_api_views_shared (shared, resource_class), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE api_views ADD CONSTRAINT FK_3565C8577E3C61F9 FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_views DROP FOREIGN KEY FK_3565C8577E3C61F9');
        $this->addSql('DROP TABLE api_views');
    }
}
