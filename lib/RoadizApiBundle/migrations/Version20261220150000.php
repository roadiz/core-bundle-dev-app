<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added administration flag to api_tokens and api_authorization_codes (existing tokens keep the administration roles)';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_tokens ADD administration TINYINT(1) DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE api_authorization_codes ADD administration TINYINT(1) DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_tokens DROP administration');
        $this->addSql('ALTER TABLE api_authorization_codes DROP administration');
    }
}
