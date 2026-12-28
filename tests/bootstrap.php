<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

/*
 * phpunit.xml.dist forces APP_DEBUG=0: kernels then skip the freshness check of every container
 * resource at boot (the suite runs about twice as fast), but never rebuild a stale container
 * either. Drop the test caches (var/cache/test*, test kernels included) whenever a file they are
 * built from changed since the previous run: config, services, entities, routes, templates,
 * translations, dependencies, and the bundle test kernels with their fixtures.
 */
$projectDir = dirname(__DIR__);
$fingerprint = hash_init('xxh128');
$sources = [
    'config', 'src', 'templates', 'translations',
    'lib/*/src', 'lib/*/config', 'lib/*/templates', 'lib/*/translations',
    'lib/*/tests/*Kernel.php', 'lib/*/tests/*/*Kernel.php', 'lib/*/tests/Fixtures', 'lib/*/tests/*/Fixtures',
    'composer.lock', 'vendor/composer/installed.json', '.env', '.env.test',
];
foreach (glob($projectDir.'/{'.implode(',', $sources).'}', GLOB_BRACE) ?: [] as $path) {
    $files = is_dir($path) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) : [new SplFileInfo($path)];
    foreach ($files as $file) {
        hash_update($fingerprint, $file->getPathname().':'.$file->getMTime().':'.$file->getSize()."\n");
    }
}
$fingerprint = hash_final($fingerprint);
$fingerprintFile = $projectDir.'/var/cache/phpunit.fingerprint';
if (!is_file($fingerprintFile) || file_get_contents($fingerprintFile) !== $fingerprint) {
    $filesystem = new Filesystem();
    $filesystem->remove(glob($projectDir.'/var/cache/test*') ?: []);
    $filesystem->dumpFile($fingerprintFile, $fingerprint);
}

/*
 * Install Roadiz database and fixtures
 * for tests
 */
$dbServerExists = passthru(sprintf(
    'APP_ENV=%s php "%s/../bin/console" --env=test doctrine:database:create --if-not-exists',
    $_ENV['APP_ENV'],
    __DIR__
), $resultCode);

/*
 * If no database server is available, we skip installation
 */
if (0 === $resultCode) {
    passthru(sprintf(
        'APP_ENV=%s php "%s/../bin/console" --env=test doctrine:migrations:migrate -n',
        $_ENV['APP_ENV'],
        __DIR__
    ));

    passthru(sprintf(
        'APP_ENV=%s php "%s/../bin/console" --env=test doctrine:fixtures:load -n',
        $_ENV['APP_ENV'],
        __DIR__
    ));
}
