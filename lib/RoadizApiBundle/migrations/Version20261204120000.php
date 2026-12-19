<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added api_authorization_codes table for the browser login flow (code stored as a SHA-256 hash)';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_authorization_codes (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, code_hash VARCHAR(64) NOT NULL, client_name VARCHAR(255) NOT NULL, redirect_uri VARCHAR(64) NOT NULL, code_challenge VARCHAR(64) NOT NULL, read_only TINYINT(1) NOT NULL, lifetime INT DEFAULT NULL, expires_at DATETIME NOT NULL, INDEX IDX_71E9B79CA76ED395 (user_id), INDEX idx_api_authorization_codes_expires_at (expires_at), UNIQUE INDEX uniq_api_authorization_codes_code_hash (code_hash), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE api_authorization_codes ADD CONSTRAINT FK_71E9B79CA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_authorization_codes DROP FOREIGN KEY FK_71E9B79CA76ED395');
        $this->addSql('DROP TABLE api_authorization_codes');
    }
}
