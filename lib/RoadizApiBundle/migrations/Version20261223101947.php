<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223101947 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added rotation of browser application tokens to api_tokens (existing tokens stay valid until they expire, without rotation)';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_tokens ADD rotated_at DATETIME DEFAULT NULL, ADD sealed_successor VARCHAR(255) DEFAULT NULL, ADD family VARCHAR(32) DEFAULT NULL, ADD session_expires_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_api_tokens_family ON api_tokens (family)');
    }

    public function down(Schema $schema): void
    {
        // Replaced tokens would be accepted again without these columns.
        $this->addSql('DELETE FROM api_tokens WHERE rotated_at IS NOT NULL');
        $this->addSql('DROP INDEX idx_api_tokens_family ON api_tokens');
        $this->addSql('ALTER TABLE api_tokens DROP rotated_at, DROP sealed_successor, DROP family, DROP session_expires_at');
    }
}
