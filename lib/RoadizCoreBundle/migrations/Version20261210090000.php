<?php

declare(strict_types=1);

namespace RZ\Roadiz\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep one attribute value translation per attribute value and translation';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        /*
         * Keep the oldest row of each duplicate set: it is the one read and updated since duplicates appeared
         * (lookups return the lowest id), so the displayed values do not change.
         */
        $this->addSql('DELETE duplicate FROM attribute_value_translations duplicate
            INNER JOIN attribute_value_translations kept
                ON kept.attribute_value = duplicate.attribute_value
                AND kept.translation_id = duplicate.translation_id
                AND kept.id < duplicate.id');
        // One statement: MySQL and MariaDB commit each DDL, a failing unique index must not leave the old one dropped.
        $this->addSql('ALTER TABLE attribute_value_translations DROP INDEX IDX_1293849B9CAA2B25FE4FBB82, ADD UNIQUE INDEX UNIQ_1293849B9CAA2B25FE4FBB82 (translation_id, attribute_value)');
    }

    public function down(Schema $schema): void
    {
        // Deleted duplicates are not restored.
        $this->addSql('ALTER TABLE attribute_value_translations DROP INDEX UNIQ_1293849B9CAA2B25FE4FBB82, ADD INDEX IDX_1293849B9CAA2B25FE4FBB82 (translation_id, attribute_value)');
    }
}
