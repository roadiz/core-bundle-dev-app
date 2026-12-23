<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Extension;

use App\Kernel;
use RZ\Roadiz\ApiBundle\Admin\Extension\AdminExtensionInterface;
use RZ\Roadiz\ApiBundle\Tests\Admin\Extension\Fixtures\EventsAdminExtension;
use RZ\Roadiz\ApiBundle\Tests\Admin\Extension\Fixtures\TestMenuProvider;
use RZ\Roadiz\ApiBundle\Tests\Admin\Extension\Fixtures\TestWebhookProvider;
use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuProviderInterface;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Kernel of the admin extension tests: the host application kernel (administration surface
 * enabled in `test`) with a test admin extension, menu provider and webhook provider, which must never
 * reach the regular `test` container.
 */
final class AdminExtensionKernel extends Kernel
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
        return parent::getCacheDir().'_admin_extension';
    }

    #[\Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register(EventsAdminExtension::class)
                ->setAutowired(true)
                ->addTag(AdminExtensionInterface::class);
            $container->register(TestMenuProvider::class)
                ->addTag(BackofficeMenuProviderInterface::TAG, ['priority' => 10]);
            $container->register(TestWebhookProvider::class)
                ->addTag('roadiz_core.custom_form_webhook_provider');
        });
    }
}
