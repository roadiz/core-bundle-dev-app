<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * App kernel of an unchanged Roadiz 2.7 project: the regular configuration of the dev app,
 * except config/packages/security.yaml, replaced by Fixtures/legacy_security.yaml (no api_admin
 * firewall). The administration surface is disabled unless $adminSurfaceEnabled is true.
 */
final class LegacySecurityKernel extends Kernel
{
    private ?string $hostProjectDir = null;

    public function __construct(
        string $environment,
        bool $debug,
        private readonly bool $adminSurfaceEnabled = false,
    ) {
        parent::__construct($environment, $debug);
    }

    #[\Override]
    public function getProjectDir(): string
    {
        // Auto-detection would stop at the bundle composer.json.
        return $this->hostProjectDir ??= (new Kernel($this->environment, $this->debug))->getProjectDir();
    }

    #[\Override]
    public function getCacheDir(): string
    {
        // The build directory defaults to the cache directory.
        return parent::getCacheDir().'_security_2_7'.($this->adminSurfaceEnabled ? '_admin' : '');
    }

    /**
     * Picked up by MicroKernelTrait::registerContainerConfiguration() (reflection on $this) in
     * place of the trait method: same imports, security.yaml swapped for the 2.7 fixture.
     */
    private function configureContainer(ContainerConfigurator $container): void
    {
        $configDir = $this->getProjectDir().'/config';

        foreach (glob($configDir.'/packages/*.{php,yaml}', \GLOB_BRACE) ?: [] as $file) {
            $container->import('security.yaml' === basename($file) ? __DIR__.'/Fixtures/legacy_security.yaml' : $file);
        }
        foreach (glob($configDir.'/packages/'.$this->environment.'/*.{php,yaml}', \GLOB_BRACE) ?: [] as $file) {
            // Tunes the administration limiters, which a disabled surface does not define.
            if (!$this->adminSurfaceEnabled && 'roadiz_api_rate_limiter.yaml' === basename($file)) {
                continue;
            }
            $container->import($file);
        }
        $container->import($configDir.'/services.yaml');
        $container->import($configDir.'/{services}_'.$this->environment.'.yaml');

        // config/packages/roadiz_api.yaml enables the surface in test: a 2.7 project does not.
        $container->extension('roadiz_api', ['admin' => ['enabled' => $this->adminSurfaceEnabled]]);
    }
}
