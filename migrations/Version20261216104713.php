<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216104713 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index realm_a_secret field on nodes_sources';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX nsapp_realm_a_secret ON nodes_sources (realm_a_secret)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX nsapp_realm_a_secret ON nodes_sources');
    }
}
