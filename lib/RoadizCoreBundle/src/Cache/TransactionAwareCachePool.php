<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Cache;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\ResettableInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A shared cache pool that is neither read nor written while a TransactionRunner::run() has uncommitted writes
 * (DeferredEffects::hasUncommittedWrites()): every item is a miss, so callers compute it from the database, which
 * sees the run's changes, and saving is a no-op, so uncommitted data never reaches the pool. Deletions and clears
 * always reach the pool. Outside such a run, it is the decorated pool.
 *
 * Build it with wrap(): a tag-aware pool keeps a tag-aware decorator, whose consumers still tag and invalidate.
 */
readonly class TransactionAwareCachePool implements CacheItemPoolInterface, ResettableInterface
{
    private AdapterInterface $bypass;

    public function __construct(
        protected CacheItemPoolInterface $pool,
        private DeferredEffects $deferredEffects,
    ) {
        // Missed items of a tag-aware pool must stay taggable.
        $this->bypass = $pool instanceof TagAwareAdapterInterface ? new TagAwareAdapter(new NullAdapter()) : new NullAdapter();
    }

    public static function wrap(CacheItemPoolInterface $pool, DeferredEffects $deferredEffects): self
    {
        return $pool instanceof TagAwareAdapterInterface
            ? new TagAwareTransactionAwareCachePool($pool, $deferredEffects)
            : new self($pool, $deferredEffects);
    }

    #[\Override]
    public function getItem(string $key): CacheItemInterface
    {
        return $this->bypassed() ? $this->bypass->getItem($key) : $this->pool->getItem($key);
    }

    #[\Override]
    public function getItems(array $keys = []): iterable
    {
        return $this->bypassed() ? $this->bypass->getItems($keys) : $this->pool->getItems($keys);
    }

    #[\Override]
    public function hasItem(string $key): bool
    {
        return !$this->bypassed() && $this->pool->hasItem($key);
    }

    #[\Override]
    public function clear(): bool
    {
        return $this->pool->clear();
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        return $this->pool->deleteItem($key);
    }

    #[\Override]
    public function deleteItems(array $keys): bool
    {
        return $this->pool->deleteItems($keys);
    }

    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->bypassed() || $this->pool->save($item);
    }

    #[\Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->bypassed() || $this->pool->saveDeferred($item);
    }

    #[\Override]
    public function commit(): bool
    {
        return $this->pool->commit();
    }

    #[\Override]
    public function reset(): void
    {
        if ($this->pool instanceof ResetInterface) {
            $this->pool->reset();
        }
    }

    private function bypassed(): bool
    {
        return $this->deferredEffects->hasUncommittedWrites();
    }
}
