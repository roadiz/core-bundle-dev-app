<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added the hash of the refresh cookie of browser application sessions to api_tokens';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_tokens ADD refresh_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_api_tokens_refresh_hash ON api_tokens (refresh_hash)');
    }

    public function down(Schema $schema): void
    {
        // Without this column, these sessions would become renewable with their bearer token.
        $this->addSql('DELETE FROM api_tokens WHERE refresh_hash IS NOT NULL');
        $this->addSql('DROP INDEX uniq_api_tokens_refresh_hash ON api_tokens');
        $this->addSql('ALTER TABLE api_tokens DROP refresh_hash');
    }
}
