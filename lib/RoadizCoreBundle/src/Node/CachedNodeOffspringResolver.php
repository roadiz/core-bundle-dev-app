<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Psr\Cache\CacheException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;
use RZ\Roadiz\Core\AbstractEntities\NodeInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final readonly class CachedNodeOffspringResolver implements CachedNodeOffspringResolverInterface
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        private AllStatusesNodeRepository $allStatusesNodeRepository,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws CacheException
     */
    #[\Override]
    public function getAllOffspringIds(NodeInterface $ancestor): array
    {
        $cacheItem = $this->cache->getItem(self::CACHE_PREFIX.$ancestor->getId());
        if (!$cacheItem->isHit()) {
            $offspringIds = $this->allStatusesNodeRepository->findAllOffspringIdByNode($ancestor);
            $cacheItem->set($offspringIds);
            $cacheItem->expiresAfter(300);
            if ($cacheItem instanceof ItemInterface && $this->cache instanceof TagAwareCacheInterface) {
                $cacheItem->tag(array_map(fn (int $nodeId) => self::CACHE_TAG_PREFIX.$nodeId, $offspringIds));
            }
            $this->cache->save($cacheItem);
        } else {
            $offspringIds = $cacheItem->get();
        }

        return $offspringIds;
    }

    /**
     * @throws InvalidArgumentException
     */
    #[\Override]
    public function purgeOffspringCache(NodeInterface $node): void
    {
        $this->cache->deleteItem(self::CACHE_PREFIX.$node->getId());
        if ($this->cache instanceof TagAwareCacheInterface) {
            /*
             * Offspring lists holding this node (its former ancestors after a move) are tagged with it.
             */
            $this->cache->invalidateTags([self::CACHE_TAG_PREFIX.$node->getId()]);
        }
        /*
         * Offspring lists of its current ancestors do not hold a new or moved node yet. Ancestors are read from the
         * entities, not from the cached ancestors query.
         */
        if ($node instanceof Node) {
            // Remember visited ancestors: a parent cycle stored in database must not loop forever.
            $visited = [spl_object_id($node) => true];
            for ($ancestor = $node->getParent(); null !== $ancestor && !isset($visited[spl_object_id($ancestor)]); $ancestor = $ancestor->getParent()) {
                $visited[spl_object_id($ancestor)] = true;
                $this->cache->deleteItem(self::CACHE_PREFIX.$ancestor->getId());
            }
        }
    }
}
