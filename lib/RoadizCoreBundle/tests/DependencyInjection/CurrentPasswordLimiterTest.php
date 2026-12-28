<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\DependencyInjection\RoadizCoreExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Core declares the limiter of the current password checks, so that they are throttled without any other bundle.
 */
final class CurrentPasswordLimiterTest extends TestCase
{
    public function testCoreDeclaresTheLimiterAndProjectsOverrideIt(): void
    {
        $project = ['rate_limiter' => ['current_password' => ['limit' => 2]]];
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('framework', $project);

        (new RoadizCoreExtension())->prepend($container);

        $configs = $container->getExtensionConfig('framework');
        self::assertSame(
            ['policy' => 'sliding_window', 'limit' => 5, 'interval' => '15 minutes'],
            $configs[0]['rate_limiter']['current_password'],
        );
        self::assertSame($project, end($configs), 'The project configuration is merged last.');
    }
}
