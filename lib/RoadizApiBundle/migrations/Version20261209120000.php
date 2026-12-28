<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added api_user_preferences table for back-office preferences (one JSON document per user)';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_user_preferences (user_id INT NOT NULL, preferences JSON NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE api_user_preferences ADD CONSTRAINT FK_2B4CA34A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_user_preferences DROP FOREIGN KEY FK_2B4CA34A76ED395');
        $this->addSql('DROP TABLE api_user_preferences');
    }
}
