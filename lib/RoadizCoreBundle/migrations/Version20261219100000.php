<?php

declare(strict_types=1);

namespace RZ\Roadiz\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219100000 extends AbstractMigration
{
    private const string PROXY_PREFIX = 'Proxies\\__CG__\\';

    public function getDescription(): string
    {
        return 'Strip the Doctrine proxy prefix from log entity classes (native lazy objects use the real class)';
    }

    public function up(Schema $schema): void
    {
        // `!` escapes the LIKE wildcards, so that backslashes stay literal on every SQL mode.
        $this->addSql(
            'UPDATE log SET entity_class = SUBSTRING(entity_class, ?) WHERE entity_class LIKE ? ESCAPE \'!\'',
            [\strlen(self::PROXY_PREFIX) + 1, str_replace('_', '!_', self::PROXY_PREFIX).'%']
        );
    }

    public function down(Schema $schema): void
    {
        // Proxy class names are not restored: they named the same entities.
    }
}
