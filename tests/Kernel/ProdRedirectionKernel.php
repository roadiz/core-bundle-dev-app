<?php

declare(strict_types=1);

namespace App\Tests\Kernel;

use App\Kernel;
use RZ\Roadiz\CoreBundle\EventSubscriber\NodeRedirectionSubscriber;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The test kernel, in its own cache namespace, with NodeRedirectionSubscriber acting as in prod.
 */
final class ProdRedirectionKernel extends Kernel
{
    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_prod_redirection';
    }

    #[\Override]
    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            #[\Override]
            public function process(ContainerBuilder $container): void
            {
                // Arguments are resolved and indexed by now: $kernelEnvironment is the second one.
                $container->getDefinition(NodeRedirectionSubscriber::class)->replaceArgument(1, 'prod');
            }
        }, PassConfig::TYPE_BEFORE_REMOVING);
    }
}
