<?php

declare(strict_types=1);

namespace RZ\Roadiz\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;

/**
 * Version20260602204708 first stored the dates of the legacy PHP-serialized log data as
 * `__PHP_Incomplete_Class` objects: rewrite them in the {date, timezone_type, timezone} form.
 */
final class Version20261220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rewrite user_log_entries dates converted as incomplete PHP objects in the JSON date form.';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative(
            // `_` is a LIKE wildcard: harmless in a prefilter, rows are checked below.
            "SELECT id, data FROM user_log_entries WHERE data LIKE '%__PHP_Incomplete_Class_Name%'"
        );

        foreach ($rows as $row) {
            $data = json_decode((string) $row['data'], true);
            if (!\is_array($data)) {
                continue;
            }
            $normalized = array_map(UserLogEntryRepository::normalizeLegacyDate(...), $data);
            if ($normalized === $data) {
                continue;
            }
            $this->addSql(
                'UPDATE user_log_entries SET data = :data WHERE id = :id',
                [
                    'data' => json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'id' => $row['id'],
                ]
            );
        }
    }

    public function down(Schema $schema): void
    {
        // The incomplete object form is not restored: it is read as the plain date form.
    }
}
