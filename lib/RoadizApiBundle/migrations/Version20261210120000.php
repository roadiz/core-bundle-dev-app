<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Widened api_authorization_codes.redirect_uri for the redirect URIs of browser applications';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_authorization_codes CHANGE redirect_uri redirect_uri VARCHAR(255) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // Pending codes live 60 seconds: drop them rather than truncate a redirect URI.
        $this->addSql('DELETE FROM api_authorization_codes');
        $this->addSql('ALTER TABLE api_authorization_codes CHANGE redirect_uri redirect_uri VARCHAR(64) NOT NULL');
    }
}
