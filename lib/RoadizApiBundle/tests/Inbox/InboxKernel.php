<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Inbox;

use App\Kernel;
use RZ\Roadiz\ApiBundle\Inbox\InboxProducerInterface;
use RZ\Roadiz\ApiBundle\Tests\Inbox\Fixtures\GroupInboxProducer;
use RZ\Roadiz\ApiBundle\Tests\Inbox\Fixtures\WebhookInboxProducer;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Kernel of the inbox tests: the host application kernel (administration surface enabled in
 * `test`) with test inbox producers, which must never reach the regular `test` container.
 */
final class InboxKernel extends Kernel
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
        return parent::getCacheDir().'_inbox';
    }

    #[\Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register(GroupInboxProducer::class)
                ->setAutowired(true)
                ->addTag(InboxProducerInterface::class);
            $container->register(WebhookInboxProducer::class)
                ->addTag(InboxProducerInterface::class);
        });
    }
}
