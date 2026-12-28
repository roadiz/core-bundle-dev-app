<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Explorer;

use Psr\Container\ContainerInterface;
use RZ\Roadiz\CoreBundle\Explorer\Provider\FoldersProvider;
use RZ\Roadiz\CoreBundle\Explorer\Provider\SettingsProvider;
use RZ\Roadiz\CoreBundle\Explorer\Provider\UsersProvider;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

final readonly class ExplorerProviderLocator
{
    /**
     * Former names, still found in node-type files: they only exist when RoadizRozierBundle is installed.
     */
    private const array FORMER_NAMES = [
        'RZ\Roadiz\RozierBundle\Explorer\Provider\FoldersProvider' => FoldersProvider::class,
        'RZ\Roadiz\RozierBundle\Explorer\Provider\SettingsProvider' => SettingsProvider::class,
        'RZ\Roadiz\RozierBundle\Explorer\Provider\UsersProvider' => UsersProvider::class,
    ];

    public function __construct(
        #[AutowireLocator('roadiz.explorer_provider')]
        private ContainerInterface $explorerProviders,
    ) {
    }

    /**
     * Current class name of a provider configured in a node-type field.
     */
    public static function resolveClass(string $providerClass): string
    {
        $providerClass = ltrim($providerClass, '\\');

        return self::FORMER_NAMES[$providerClass] ?? $providerClass;
    }

    /**
     * @param class-string<ExplorerProviderInterface> $providerClass
     */
    public function getProvider(string $providerClass): ExplorerProviderInterface
    {
        /** @var class-string<ExplorerProviderInterface> $providerClass */
        $providerClass = self::resolveClass($providerClass);
        if ($this->explorerProviders->has($providerClass)) {
            return $this->explorerProviders->get($providerClass);
        }

        return new $providerClass();
    }
}
