<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Cache;

use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Contracts\Cache\CacheTrait;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * TransactionAwareCachePool of a tag-aware pool: tag invalidations always reach the pool, get() goes through the
 * bypassable getItem() and save(), and items stay taggable while bypassed.
 */
final readonly class TagAwareTransactionAwareCachePool extends TransactionAwareCachePool implements TagAwareAdapterInterface, TagAwareCacheInterface
{
    use CacheTrait;

    #[\Override]
    public function getItem(mixed $key): CacheItem
    {
        \assert(\is_string($key));
        $item = parent::getItem($key);
        \assert($item instanceof CacheItem);

        return $item;
    }

    #[\Override]
    public function clear(string $prefix = ''): bool
    {
        return $this->tagAwarePool()->clear($prefix);
    }

    #[\Override]
    public function invalidateTags(array $tags): bool
    {
        return $this->tagAwarePool()->invalidateTags($tags);
    }

    private function tagAwarePool(): TagAwareAdapterInterface
    {
        \assert($this->pool instanceof TagAwareAdapterInterface);

        return $this->pool;
    }
}
