<?php

declare(strict_types=1);

namespace RZ\Roadiz\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add custom form and custom form field translations, and the locale of custom form answers';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE custom_form_translations (id INT AUTO_INCREMENT NOT NULL, custom_form_id INT NOT NULL, translation_id INT NOT NULL, display_name VARCHAR(250) DEFAULT NULL, description LONGTEXT DEFAULT NULL, email LONGTEXT DEFAULT NULL, group_labels JSON DEFAULT NULL, UNIQUE INDEX cform_translation_unique (custom_form_id, translation_id), INDEX IDX_5EBFF56858AFF2B0 (custom_form_id), INDEX IDX_5EBFF5689CAA2B25 (translation_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE custom_form_field_translations (id INT AUTO_INCREMENT NOT NULL, custom_form_field_id INT NOT NULL, translation_id INT NOT NULL, label VARCHAR(250) DEFAULT NULL, description LONGTEXT DEFAULT NULL, placeholder VARCHAR(250) DEFAULT NULL, choice_labels JSON DEFAULT NULL, UNIQUE INDEX cffield_translation_unique (custom_form_field_id, translation_id), INDEX IDX_4CF2FA667F13CC0F (custom_form_field_id), INDEX IDX_4CF2FA669CAA2B25 (translation_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE custom_form_translations ADD CONSTRAINT FK_5EBFF56858AFF2B0 FOREIGN KEY (custom_form_id) REFERENCES custom_forms (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE custom_form_translations ADD CONSTRAINT FK_5EBFF5689CAA2B25 FOREIGN KEY (translation_id) REFERENCES translations (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE custom_form_field_translations ADD CONSTRAINT FK_4CF2FA667F13CC0F FOREIGN KEY (custom_form_field_id) REFERENCES custom_form_fields (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE custom_form_field_translations ADD CONSTRAINT FK_4CF2FA669CAA2B25 FOREIGN KEY (translation_id) REFERENCES translations (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE custom_form_answers ADD locale VARCHAR(10) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE custom_form_field_translations');
        $this->addSql('DROP TABLE custom_form_translations');
        $this->addSql('ALTER TABLE custom_form_answers DROP locale');
    }
}
