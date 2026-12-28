<?php

declare(strict_types=1);

namespace RZ\Roadiz\RoadizApiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211094317 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added api_signals table (signal of a saved view) and its targeted users and groups, subscribers and mutes';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        // MySQL and MariaDB commit each DDL statement.
        return false;
    }

    public function up(Schema $schema): void
    {
        $options = 'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB';
        $this->addSql('CREATE TABLE api_signals (id INT AUTO_INCREMENT NOT NULL, frequency VARCHAR(16) NOT NULL, priority VARCHAR(8) DEFAULT \'normal\' NOT NULL, next_run_at DATETIME NOT NULL, last_run_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, view_id INT NOT NULL, UNIQUE INDEX UNIQ_3B93B16A31518C7 (view_id), INDEX idx_api_signals_next_run (next_run_at), PRIMARY KEY(id)) '.$options);
        $this->addSql('CREATE TABLE api_signal_users (signal_id INT NOT NULL, user_id INT NOT NULL, INDEX IDX_D146CF26D0CE460B (signal_id), INDEX IDX_D146CF26A76ED395 (user_id), PRIMARY KEY(signal_id, user_id)) '.$options);
        $this->addSql('CREATE TABLE api_signal_groups (signal_id INT NOT NULL, group_id INT NOT NULL, INDEX IDX_FB73233BD0CE460B (signal_id), INDEX IDX_FB73233BFE54D947 (group_id), PRIMARY KEY(signal_id, group_id)) '.$options);
        $this->addSql('CREATE TABLE api_signal_subscribers (signal_id INT NOT NULL, user_id INT NOT NULL, INDEX IDX_CA069FBED0CE460B (signal_id), INDEX IDX_CA069FBEA76ED395 (user_id), PRIMARY KEY(signal_id, user_id)) '.$options);
        $this->addSql('CREATE TABLE api_signal_mutes (signal_id INT NOT NULL, user_id INT NOT NULL, INDEX IDX_BCDA0168D0CE460B (signal_id), INDEX IDX_BCDA0168A76ED395 (user_id), PRIMARY KEY(signal_id, user_id)) '.$options);
        $this->addSql('ALTER TABLE api_signals ADD CONSTRAINT FK_3B93B16A31518C7 FOREIGN KEY (view_id) REFERENCES api_views (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_users ADD CONSTRAINT FK_D146CF26D0CE460B FOREIGN KEY (signal_id) REFERENCES api_signals (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_users ADD CONSTRAINT FK_D146CF26A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_groups ADD CONSTRAINT FK_FB73233BD0CE460B FOREIGN KEY (signal_id) REFERENCES api_signals (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_groups ADD CONSTRAINT FK_FB73233BFE54D947 FOREIGN KEY (group_id) REFERENCES usergroups (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_subscribers ADD CONSTRAINT FK_CA069FBED0CE460B FOREIGN KEY (signal_id) REFERENCES api_signals (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_subscribers ADD CONSTRAINT FK_CA069FBEA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_mutes ADD CONSTRAINT FK_BCDA0168D0CE460B FOREIGN KEY (signal_id) REFERENCES api_signals (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE api_signal_mutes ADD CONSTRAINT FK_BCDA0168A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE api_signal_mutes');
        $this->addSql('DROP TABLE api_signal_subscribers');
        $this->addSql('DROP TABLE api_signal_groups');
        $this->addSql('DROP TABLE api_signal_users');
        $this->addSql('DROP TABLE api_signals');
    }
}
