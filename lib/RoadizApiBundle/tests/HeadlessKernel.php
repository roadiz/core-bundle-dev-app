<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests;

use App\Kernel;
use RZ\Roadiz\RozierBundle\RoadizRozierBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * App kernel of a project without RoadizRozierBundle (installed here, but not registered): the regular configuration
 * of the dev app, except the bundle, its configuration and routes, and security.yaml, replaced by
 * Fixtures/headless_security.yaml, which is the documented one.
 */
final class HeadlessKernel extends Kernel
{
    private ?string $hostProjectDir = null;

    #[\Override]
    public function getProjectDir(): string
    {
        // Auto-detection would stop at the bundle composer.json.
        return $this->hostProjectDir ??= (new Kernel($this->environment, $this->debug))->getProjectDir();
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_headless';
    }

    #[\Override]
    public function registerBundles(): iterable
    {
        foreach (parent::registerBundles() as $bundle) {
            if (!$bundle instanceof RoadizRozierBundle) {
                yield $bundle;
            }
        }
    }

    /**
     * Picked up by MicroKernelTrait::registerContainerConfiguration() (reflection on $this) in place of the trait method.
     */
    private function configureContainer(ContainerConfigurator $container): void
    {
        $configDir = $this->getProjectDir().'/config';

        foreach (glob($configDir.'/packages/*.{php,yaml}', \GLOB_BRACE) ?: [] as $file) {
            match (basename($file)) {
                // csrf.yaml: added by the Flex recipe of symfony/form when dependencies are installed in CI.
                'roadiz_rozier.yaml', 'csrf.yaml' => null,
                'security.yaml' => $container->import(__DIR__.'/Fixtures/headless_security.yaml'),
                default => $container->import($file),
            };
        }
        $container->import($configDir.'/packages/'.$this->environment.'/*.{php,yaml}');
        $container->import($configDir.'/services.yaml');
        $container->import($configDir.'/{services}_'.$this->environment.'.yaml');
    }

    /**
     * Picked up by MicroKernelTrait::loadRoutes(), as configureContainer().
     */
    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir().'/config/{routes}/*.{php,yaml}');
        $routes->import(__DIR__.'/Fixtures/headless_routes.yaml');
    }
}
