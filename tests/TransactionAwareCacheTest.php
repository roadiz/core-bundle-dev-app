<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolver;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Inside a TransactionRunner::run() with uncommitted writes, cached services compute from the database, which sees
 * the run's changes, and write nothing to the shared pool; after the run, they use the pool again.
 */
final class TransactionAwareCacheTest extends KernelTestCase
{
    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function tearDown(): void
    {
        self::getContainer()->get('services_resetter')->reset();
        $em = $this->em();
        foreach (array_reverse($this->created) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        parent::tearDown();
    }

    public function testOffspringAreReadFromTheDatabaseDuringTheRun(): void
    {
        $parent = $this->createNode();
        $resolver = self::getContainer()->get(CachedNodeOffspringResolver::class);
        $pool = self::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
        $key = CachedNodeOffspringResolverInterface::CACHE_PREFIX.$parent->getId();
        $before = $resolver->getAllOffspringIds($parent);
        self::assertSame($before, $pool->getItem($key)->get());

        try {
            $this->runner()->run(function () use ($parent, $resolver, $pool, $key, $before): void {
                $child = $this->createNode($parent);
                self::assertContains($child->getId(), $resolver->getAllOffspringIds($parent), 'Fresh during the run.');
                self::assertSame($before, $pool->getItem($key)->get(), 'Stale in the pool, and nothing written to it.');
                throw new \RuntimeException('Rolled back.');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException) {
        }
        self::assertFalse($this->effects()->hasUncommittedWrites());
        self::assertSame($before, $resolver->getAllOffspringIds($parent), 'The pool serves again after the rollback.');

        self::getContainer()->get('services_resetter')->reset();
        $parent = $this->em()->find(Node::class, $parent->getId()) ?? throw new \LogicException('Parent not found.');
        $childId = $this->runner()->run(fn () => $this->createNode($parent)->getId());
        self::assertFalse($pool->hasItem($key), 'Purged after the commit.');
        self::assertContains($childId, $resolver->getAllOffspringIds($parent));
        self::assertTrue($pool->hasItem($key), 'Cached again outside the run.');
    }

    public function testRealmDecisionsIgnoreTheMemoAndThePoolDuringTheRun(): void
    {
        $resolver = self::getContainer()->get(RealmResolver::class);
        $ids = function () use ($resolver): array {
            $ids = array_map(fn (RealmInterface $realm) => $realm->getId(), [...$resolver->getGrantedRealms(), ...$resolver->getDeniedRealms()]);
            sort($ids);

            return $ids;
        };
        $before = $ids();

        try {
            $this->runner()->run(function () use ($ids): void {
                $realm = (new Realm())->setName('tx-cache-'.uniqid())->setType(RealmInterface::TYPE_ROLE)->setRole('ROLE_SUPERADMIN');
                $this->em()->persist($realm);
                $this->em()->flush();
                self::assertContains($realm->getId(), $ids(), 'Fresh during the run.');
                throw new \RuntimeException('Rolled back.');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException) {
        }

        self::assertSame($before, $ids(), 'Nothing of the run was kept in the memo or the pool.');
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
        $container->get(EventDispatcherInterface::class)->dispatch(new NodeCreatedEvent($node));
        $this->created[] = (int) $node->getId();

        return $node;
    }

    private function runner(): TransactionRunner
    {
        return new TransactionRunner(self::getContainer()->get(ManagerRegistry::class), $this->effects());
    }

    private function effects(): DeferredEffects
    {
        return self::getContainer()->get(DeferredEffects::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
