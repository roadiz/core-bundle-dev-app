<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Explorer;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\DependencyInjection\Compiler\ExplorerItemFactoryCompilerPass;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Explorer\EntityExplorerItemFactory;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemFactoryInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class EntityExplorerItemTest extends TestCase
{
    /**
     * @return iterable<string, array{PersistableInterface, string, 2?: array<string, string>}>
     */
    public static function provideEntities(): iterable
    {
        yield 'setting' => [(new Setting())->setName('site_name'), 'site_name'];
        yield 'user' => [(new User())->setUsername('jane'), 'jane'];
        yield 'named user' => [(new User())->setUsername('jane')->setFirstName('Jane')->setLastName('Doe'), 'Jane Doe'];
        yield 'custom form' => [(new CustomForm())->setDisplayName('Contact us'), 'Contact us'];
        yield 'folder' => [(new Folder())->setFolderName('press'), 'press'];
        yield 'tag' => [(new Tag())->setTagName('news'), 'news'];

        $node = (new Node())->setNodeName('about');
        yield 'node without source' => [$node, 'about'];
        $translation = (new Translation())->setLocale('en')->setDefaultTranslation(true);
        $source = (new NodesSources($node = (new Node())->setNodeName('about'), $translation))->setTitle('About us');
        yield 'node source' => [$source, 'About us'];
        $node->getNodeSources()->add($source);
        yield 'node' => [$node, 'About us'];

        $entity = new class implements PersistableInterface {
            public function getId(): int
            {
                return 7;
            }

            public function getHeadline(): string
            {
                return 'Season 2027';
            }
        };
        yield 'project entity' => [$entity, 'Season 2027', ['displayable' => 'getHeadline']];
        yield 'project entity without configuration' => [$entity, '7'];
    }

    /**
     * @param array{displayable?: string} $configuration
     *
     * @dataProvider provideEntities
     */
    public function testLabel(PersistableInterface $entity, string $label, array $configuration = []): void
    {
        $item = (new EntityExplorerItemFactory())->createForEntity($entity, $configuration);

        self::assertSame($label, $item->getDisplayable());
        self::assertSame($entity, $item->getOriginal());
    }

    public function testOtherFactoriesComeFirst(): void
    {
        $container = new ContainerBuilder();
        (new ExplorerItemFactoryCompilerPass())->process($container);
        self::assertSame(EntityExplorerItemFactory::class, (string) $container->getAlias(ExplorerItemFactoryInterface::class));

        $container = new ContainerBuilder();
        $container->register(ExplorerItemFactoryInterface::class, \stdClass::class);
        (new ExplorerItemFactoryCompilerPass())->process($container);
        self::assertFalse($container->hasAlias(ExplorerItemFactoryInterface::class));
    }

    /**
     * An alias made by the services of Core would replace the factory of a bundle registered before it.
     */
    public function testCoreServicesDoNotAliasTheFactory(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 4));
        (new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config')))->load('services.yaml');

        self::assertTrue($container->hasDefinition(EntityExplorerItemFactory::class));
        self::assertFalse($container->has(ExplorerItemFactoryInterface::class));
    }
}
