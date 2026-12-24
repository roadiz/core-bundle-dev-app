<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior;

use App\Kernel;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State\BehaviorGadgetProvider;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State\BehaviorGadgetTranslationsHandler;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State\BehaviorThingProvider;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State\BehaviorThingRouter;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State\BehaviorThingTranslationsHandler;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State\BehaviorThingVersionReverter;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State\BehaviorThingVoter;
use RZ\Roadiz\CoreBundle\Logger\DoctrineHandler;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Kernel of the behaviour tests: the host application kernel (administration surface enabled in `test`) with a
 * third-party-like admin resource declaring every behaviour (Fixtures/), its entity (table created by the tests),
 * voter, provider, translations handler (service-backed) and version reverter, a second resource with generic
 * translations (BehaviorGadget), the router of its public URLs, a preview role few personas hold, and the Doctrine log handler on the `app` channel, as in a project.
 * None of them must reach the regular `test` container.
 */
final class AdminBehaviorKernel extends Kernel
{
    /** Held by the `admin` persona, not by `editor`. */
    public const string PREVIEW_ROLE = 'ROLE_ACCESS_REALMS';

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
        return parent::getCacheDir().'_admin_behavior';
    }

    #[\Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('api_platform', [
                'mapping' => ['paths' => [__DIR__.'/Fixtures/admin_resources']],
            ]);
            $container->loadFromExtension('doctrine', ['orm' => ['entity_managers' => ['default' => ['mappings' => [
                'RoadizApiTestBehaviorFixtures' => [
                    'is_bundle' => false,
                    'type' => 'attribute',
                    'dir' => __DIR__.'/Fixtures/Entity',
                    'prefix' => 'RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity',
                ],
            ]]]]]);
            $container->loadFromExtension('monolog', ['handlers' => [
                'roadiz_api_test_doctrine' => ['type' => 'service', 'id' => DoctrineHandler::class, 'channels' => ['app']],
            ]]);
            $container->loadFromExtension('roadiz_core', ['previewRequiredRoleName' => self::PREVIEW_ROLE]);
            $container->register(BehaviorThingRouter::class)->addTag('router', ['priority' => -10]);
            foreach ([BehaviorThingProvider::class, BehaviorThingTranslationsHandler::class, BehaviorThingVoter::class, BehaviorThingVersionReverter::class, BehaviorGadgetProvider::class, BehaviorGadgetTranslationsHandler::class] as $class) {
                $container->register($class)->setAutowired(true)->setAutoconfigured(true);
            }
        });
    }
}
