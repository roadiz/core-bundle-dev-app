<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\DependencyInjection\Compiler;

use RZ\Roadiz\CoreBundle\Security\User\JwtUserProvider;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Every `lexik_jwt` user provider inherits this parent definition: swapping its class
 * keeps each provider's configuration and drops the in-memory user cache.
 */
final class JwtUserProviderCompilerPass implements CompilerPassInterface
{
    private const string PARENT_ID = 'lexik_jwt_authentication.security.jwt_user_provider';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::PARENT_ID)) {
            $container->getDefinition(self::PARENT_ID)->setClass(JwtUserProvider::class);
        }
    }
}
