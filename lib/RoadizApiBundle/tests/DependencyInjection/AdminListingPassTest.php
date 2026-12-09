<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\AdminListingPass;
use RZ\Roadiz\ApiBundle\Tests\DependencyInjection\Fixtures\NodeListingVariant;
use RZ\Roadiz\ApiBundle\Tests\DependencyInjection\Fixtures\OtherNodeListing;
use RZ\Roadiz\ApiBundle\Tests\DependencyInjection\Fixtures\PlainNodeListing;
use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

final class AdminListingPassTest extends TestCase
{
    /**
     * @param list<class-string<AdminListingInterface>> $classes
     */
    private static function compile(array $classes): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(AdminListingRegistry::class, AdminListingRegistry::class)->setPublic(true);
        foreach ($classes as $class) {
            $container->register($class, $class)->addTag(AdminListingInterface::class);
        }
        $container->addCompilerPass(new AdminListingPass());
        $container->compile();

        return $container;
    }

    public function testListingsAreIndexedByClassAndOperation(): void
    {
        $registry = self::compile([PlainNodeListing::class, NodeListingVariant::class])->get(AdminListingRegistry::class);
        self::assertInstanceOf(AdminListingRegistry::class, $registry);

        self::assertInstanceOf(PlainNodeListing::class, $registry->get(Node::class));
        self::assertInstanceOf(NodeListingVariant::class, $registry->get(Node::class, 'variant'));
        self::assertNull($registry->get(Node::class, 'unknown'));
        self::assertSame([Node::class, Node::class.'::variant'], array_keys($registry->all()));
    }

    public function testDuplicatePairIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('Admin listings "%s" and "%s" both list "%s"', PlainNodeListing::class, OtherNodeListing::class, Node::class));

        self::compile([PlainNodeListing::class, OtherNodeListing::class]);
    }
}
