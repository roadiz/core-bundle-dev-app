<?php

declare(strict_types=1);

namespace RZ\Roadiz\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215094237 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add custom form success message and confirmation email subject, with their translations';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_forms ADD success_message LONGTEXT DEFAULT NULL, ADD confirmation_email_subject VARCHAR(250) DEFAULT NULL');
        $this->addSql('ALTER TABLE custom_form_translations ADD success_message LONGTEXT DEFAULT NULL, ADD confirmation_email_subject VARCHAR(250) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE custom_forms DROP success_message, DROP confirmation_email_subject');
        $this->addSql('ALTER TABLE custom_form_translations DROP success_message, DROP confirmation_email_subject');
    }
}
