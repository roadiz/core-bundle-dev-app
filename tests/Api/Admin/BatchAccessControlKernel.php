<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Yaml\Yaml;

/**
 * App kernel of the `test` environment whose `access_control` starts with one more rule, denying the node tags
 * operation to everybody: the batch must apply it to its operations as the firewall does to requests.
 */
final class BatchAccessControlKernel extends Kernel
{
    public const string DENIED_PATH = '^/api/admin/nodes/[0-9]+/tags$';

    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_batch_access_control';
    }

    /**
     * Picked up by MicroKernelTrait::registerContainerConfiguration() in place of the trait method: same imports,
     * security.yaml loaded with the extra rule (access_control cannot be declared twice).
     */
    private function configureContainer(ContainerConfigurator $container): void
    {
        $configDir = $this->getProjectDir().'/config';

        foreach (glob($configDir.'/packages/*.{php,yaml}', \GLOB_BRACE) ?: [] as $file) {
            if ('security.yaml' !== basename($file)) {
                $container->import($file);
                continue;
            }
            $config = Yaml::parseFile($file);
            array_unshift($config['security']['access_control'], ['path' => self::DENIED_PATH, 'roles' => 'ROLE_BATCH_TEST_DENIED']);
            $container->extension('security', $config['security']);
            $container->extension('security', $config['when@'.$this->environment]['security'] ?? []);
        }
        foreach (glob($configDir.'/packages/'.$this->environment.'/*.{php,yaml}', \GLOB_BRACE) ?: [] as $file) {
            $container->import($file);
        }
        $container->import($configDir.'/services.yaml');
        $container->import($configDir.'/{services}_'.$this->environment.'.yaml');
    }
}
