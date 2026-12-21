<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Kernel\TagAwareCacheKernel;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolver;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * With a tag-aware "cache.app", the offspring resolver gets a tag-aware TransactionAwareCachePool: a node moved out
 * of a chroot leaves the cached offspring of its former ancestors (tag invalidation), so NodeVoter stops granting it.
 */
final class TagAwareOffspringCacheTest extends KernelTestCase
{
    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected static function getKernelClass(): string
    {
        return TagAwareCacheKernel::class;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        parent::tearDown();
    }

    public function testNodeMovedOutOfAChrootLeavesItsCachedOffspring(): void
    {
        $container = self::getContainer();
        $pool = $container->get('cache.app');
        self::assertInstanceOf(TagAwareAdapterInterface::class, $pool);
        $resolver = $container->get(CachedNodeOffspringResolver::class);
        $injected = (new \ReflectionProperty(CachedNodeOffspringResolver::class, 'cache'))->getValue($resolver);
        self::assertInstanceOf(TagAwareCacheInterface::class, $injected, 'The decorator keeps the pool tag-aware.');

        $chroot = $this->createNode();
        $node = $this->createNode($chroot);
        $outside = $this->createNode();
        self::assertContains($node->getId(), $resolver->getAllOffspringIds($chroot));
        self::assertTrue($pool->hasItem(CachedNodeOffspringResolverInterface::CACHE_PREFIX.$chroot->getId()), 'Cached.');

        $node->setParent($outside);
        $this->em()->flush();
        $container->get(EventDispatcherInterface::class)->dispatch(new NodeUpdatedEvent($node));

        self::assertNotContains($node->getId(), $resolver->getAllOffspringIds($chroot));
        self::assertContains($node->getId(), $resolver->getAllOffspringIds($outside));
    }

    private function createNode(?Node $parent = null): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);
        $node = $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation, parent: $parent, flush: true)
            ->getNode();
        $this->created[] = (int) $node->getId();

        return $node;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
