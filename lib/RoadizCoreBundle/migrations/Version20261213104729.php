<?php

declare(strict_types=1);

namespace RZ\Roadiz\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * AbstractField declares an index on group_name_canonical, but custom_form_fields never got it:
 * Doctrine ORM 3 applies the inherited index, so doctrine:schema:validate reports it as missing.
 * Guarded for projects that already created it with doctrine:schema:update.
 */
final class Version20261213104729 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the missing group_name_canonical index on custom_form_fields.';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('custom_form_fields')->hasIndex('IDX_4A3782EC4BAF07A4')) {
            $this->addSql('CREATE INDEX IDX_4A3782EC4BAF07A4 ON custom_form_fields (group_name_canonical)');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_4A3782EC4BAF07A4 ON custom_form_fields');
    }
}
