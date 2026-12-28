<?php

declare(strict_types=1);

namespace RZ\Roadiz\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add custom form answers processing and index answers by custom form and locale';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_form_answers ADD processed_at DATETIME DEFAULT NULL, ADD processed_by VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE INDEX answer_customform_locale ON custom_form_answers (custom_form_id, locale)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX answer_customform_locale ON custom_form_answers');
        $this->addSql('ALTER TABLE custom_form_answers DROP processed_at, DROP processed_by');
    }
}
