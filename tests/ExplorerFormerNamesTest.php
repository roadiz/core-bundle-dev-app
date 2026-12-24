<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemFactoryInterface;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderLocator;
use RZ\Roadiz\CoreBundle\Explorer\Provider\FoldersProvider;
use RZ\Roadiz\CoreBundle\Explorer\Provider\SettingsProvider;
use RZ\Roadiz\CoreBundle\Explorer\Provider\UsersProvider;
use RZ\Roadiz\RozierBundle\Explorer\ExplorerItemFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Explorer providers moved from RoadizRozierBundle to RoadizCoreBundle: node-type files and projects name the former ones.
 */
final class ExplorerFormerNamesTest extends KernelTestCase
{
    private const string FORMER_NAMESPACE = 'RZ\Roadiz\RozierBundle\Explorer\\';

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function provideClasses(): iterable
    {
        foreach ([FoldersProvider::class, SettingsProvider::class, UsersProvider::class] as $class) {
            yield $class => [str_replace('CoreBundle', 'RozierBundle', $class), $class];
        }
    }

    /**
     * @param class-string $class
     *
     * @dataProvider provideClasses
     */
    public function testFormerNameIsTheSameClass(string $formerName, string $class): void
    {
        self::assertTrue(class_exists($class));
        self::assertTrue(class_exists($formerName, false), 'Known without autoload: instanceof never triggers it.');
        self::assertSame($class, (new \ReflectionClass($formerName))->getName());
    }

    /**
     * Another process: the current class must not be loaded first.
     */
    public function testFormerNameIsAutoloadedFirst(): void
    {
        $code = 'require $argv[1]; exit((new ReflectionClass($argv[2]))->getName() === $argv[3] ? 0 : 1);';
        exec(implode(' ', array_map(escapeshellarg(...), [
            \PHP_BINARY, '-d', 'error_reporting='.(\E_ALL & ~\E_USER_DEPRECATED), '-r', $code,
            \dirname(__DIR__).'/vendor/autoload.php', self::FORMER_NAMESPACE.'Provider\SettingsProvider', SettingsProvider::class,
        ])).' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
    }

    public function testProvidersAreFoundByBothNames(): void
    {
        self::bootKernel();
        $locator = static::getContainer()->get(ExplorerProviderLocator::class);
        self::assertInstanceOf(ExplorerProviderLocator::class, $locator);
        self::assertInstanceOf(ExplorerItemFactory::class, static::getContainer()->get(ExplorerItemFactoryInterface::class));

        foreach ([FoldersProvider::class, SettingsProvider::class, UsersProvider::class] as $class) {
            $formerName = str_replace('CoreBundle', 'RozierBundle', $class);
            self::assertSame($class, ExplorerProviderLocator::resolveClass('\\'.$formerName));
            /* @var class-string<\RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderInterface> $formerName */
            self::assertSame($locator->getProvider($class), $locator->getProvider($formerName));
            // Service of the container, not the bare instance of the fallback.
            self::assertIsArray($locator->getProvider($formerName)->getItems());
        }
    }
}
