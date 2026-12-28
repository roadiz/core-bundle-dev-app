<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Migrations;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\AvailableMigration;
use Doctrine\Migrations\Version\AlphabeticalComparator;
use Doctrine\Migrations\Version\Version;
use RZ\Roadiz\ApiBundle\DependencyInjection\RoadizApiExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * RoadizApiBundle migrations depend on Core tables and must run after them:
 * - with Doctrine's default comparator (FQCN sorted by strcmp), thanks to their namespace;
 * - with a timestamp comparator (the app's ProjectVersionComparator), thanks to their
 *   timestamp. tests/bootstrap.php migrates an empty test database with it, the last
 *   test checks that this migration went through.
 */
final class MigrationOrderTest extends KernelTestCase
{
    private const string CORE_NAMESPACE = 'RZ\Roadiz\Migrations';

    private function getDependencyFactory(): DependencyFactory
    {
        $dependencyFactory = static::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $dependencyFactory);

        return $dependencyFactory;
    }

    /**
     * @return list<Version>
     */
    private function getAvailableVersions(string $namespace): array
    {
        $versions = array_map(
            fn (AvailableMigration $migration) => $migration->getVersion(),
            $this->getDependencyFactory()->getMigrationRepository()->getMigrations()->getItems()
        );

        return array_values(array_filter(
            $versions,
            fn (Version $version) => str_starts_with((string) $version, $namespace.'\\')
        ));
    }

    public function testApiBundleMigrationsDirectoryIsRegistered(): void
    {
        $directories = $this->getDependencyFactory()->getConfiguration()->getMigrationDirectories();

        self::assertSame('DoctrineMigrations', array_key_first($directories), '`doctrine:migrations:diff -n` writes in the first directory.');
        self::assertArrayHasKey(RoadizApiExtension::MIGRATIONS_NAMESPACE, $directories);
        self::assertSame(
            realpath(\dirname(__DIR__, 2).'/migrations'),
            realpath($directories[RoadizApiExtension::MIGRATIONS_NAMESPACE])
        );
    }

    public function testDefaultComparatorSortsApiBundleMigrationsAfterCore(): void
    {
        $comparator = new AlphabeticalComparator();
        $coreVersions = $this->getAvailableVersions(self::CORE_NAMESPACE);
        self::assertNotEmpty($coreVersions);
        usort($coreVersions, $comparator->compare(...));
        $latestCoreVersion = end($coreVersions);

        $apiVersions = $this->getAvailableVersions(RoadizApiExtension::MIGRATIONS_NAMESPACE);
        // Earliest possible version: keeps the namespace check meaningful before the first migration exists.
        $apiVersions[] = new Version(RoadizApiExtension::MIGRATIONS_NAMESPACE.'\Version00000000000000');

        foreach ($apiVersions as $apiVersion) {
            self::assertGreaterThan(
                0,
                $comparator->compare($apiVersion, $latestCoreVersion),
                sprintf('%s must sort after %s.', $apiVersion, $latestCoreVersion)
            );
        }
    }

    public function testConfiguredComparatorMigratedTheEmptyTestDatabase(): void
    {
        $statusCalculator = $this->getDependencyFactory()->getMigrationStatusCalculator();

        self::assertSame(
            [],
            array_map('strval', array_map(
                fn (AvailableMigration $migration) => $migration->getVersion(),
                $statusCalculator->getNewMigrations()->getItems()
            )),
            'tests/bootstrap.php left migrations unexecuted: check their timestamps against the Core migrations they depend on.'
        );
    }
}
