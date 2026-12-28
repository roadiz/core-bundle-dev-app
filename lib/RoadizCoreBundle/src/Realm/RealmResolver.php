<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Realm;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RealmVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * getGrantedRealms()/getDeniedRealms()/hasRealms()/hasRealmsWithSerializationGroup()
 * memoize their result for the lifetime of this instance: the "app" cache pool is a
 * raw Redis adapter with no in-request layer in front of it, so without this, every
 * caller (NodesSourcesRepository now calls getDeniedRealms() on every query) would
 * pay a Redis round-trip each time instead of once. ResetInterface clears the memo
 * between requests/messages so long-lived Messenger workers don't serve stale grants
 * for the process lifetime.
 *
 * Shared cache entries are tagged with CACHE_TAG, invalidated whenever a realm changes. While a
 * TransactionRunner::run() has uncommitted writes, neither the shared cache nor the memo is read or written: the
 * decisions are computed from the database, which sees the run's changes.
 */
final class RealmResolver implements RealmResolverInterface, ResetInterface
{
    public const string CACHE_TAG = 'realms';

    private ?array $grantedRealms = null;
    private ?array $deniedRealms = null;
    private ?bool $hasRealms = null;
    private ?bool $hasRealmsWithSerializationGroup = null;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly Security $security,
        private readonly TagAwareCacheInterface $cache,
        private readonly ?DeferredEffects $deferredEffects = null,
    ) {
    }

    #[\Override]
    public function getRealms(?Node $node): array
    {
        if (null === $node) {
            return [];
        }

        return $this->managerRegistry->getRepository(Realm::class)->findByNode($node);
    }

    #[\Override]
    public function getRealmsWithSerializationGroup(?Node $node): array
    {
        if (null === $node) {
            return [];
        }

        return $this->managerRegistry->getRepository(Realm::class)->findByNodeWithSerializationGroup($node);
    }

    #[\Override]
    public function isGranted(RealmInterface $realm): bool
    {
        return $this->security->isGranted(RealmVoter::READ, $realm);
    }

    #[\Override]
    public function denyUnlessGranted(RealmInterface $realm): void
    {
        if (!$this->isGranted($realm)) {
            throw new UnauthorizedHttpException($realm->getChallenge(), 'WebResponse was denied by Realm authorization, check Www-Authenticate header');
        }
    }

    /**
     * Role and user realm decisions only depend on the token: the cache key is built
     * from the token class, the exact user identifier and the token roles.
     */
    private function getTokenCacheKey(): string
    {
        $token = $this->security->getToken();
        $roles = $token?->getRoleNames() ?? [];
        sort($roles);

        return hash('sha256', serialize([null !== $token ? $token::class : null, $token?->getUserIdentifier(), $roles]));
    }

    /**
     * Plain-password realm decisions depend on the current request credentials:
     * they are evaluated on each call and never stored in the shared cache.
     *
     * @return array{granted: RealmInterface[], denied: RealmInterface[]}
     */
    private function resolveRealms(): array
    {
        $decisions = $this->cached('realms_decisions_'.$this->getTokenCacheKey(), 'PT1H', function (): array {
            $decisions = ['granted' => [], 'denied' => [], 'password' => []];
            foreach ($this->managerRegistry->getRepository(Realm::class)->findBy([]) as $realm) {
                if (RealmInterface::TYPE_PLAIN_PASSWORD === $realm->getType()) {
                    $decisions['password'][] = $realm;
                } elseif ($this->isGranted($realm)) {
                    $decisions['granted'][] = $realm;
                } else {
                    $decisions['denied'][] = $realm;
                }
            }

            return $decisions;
        });

        ['granted' => $granted, 'denied' => $denied, 'password' => $passwordRealms] = $decisions;
        foreach ($passwordRealms as $realm) {
            if ($this->isGranted($realm)) {
                $granted[] = $realm;
            } else {
                $denied[] = $realm;
            }
        }

        if (!$this->bypassed()) {
            $this->grantedRealms = $granted;
            $this->deniedRealms = $denied;
        }

        return ['granted' => $granted, 'denied' => $denied];
    }

    #[\Override]
    public function getGrantedRealms(): array
    {
        return ($this->bypassed() ? null : $this->grantedRealms) ?? $this->resolveRealms()['granted'];
    }

    #[\Override]
    public function getDeniedRealms(): array
    {
        return ($this->bypassed() ? null : $this->deniedRealms) ?? $this->resolveRealms()['denied'];
    }

    /**
     * @template T
     *
     * @param \Closure(): T $compute
     *
     * @return T
     */
    private function cached(string $key, string $ttl, \Closure $compute): mixed
    {
        if ($this->bypassed()) {
            return $compute();
        }

        return $this->cache->get($key, function (ItemInterface $item) use ($ttl, $compute): mixed {
            $item->tag(self::CACHE_TAG);
            $item->expiresAfter(new \DateInterval($ttl));

            return $compute();
        });
    }

    /**
     * A run with uncommitted writes: the memo, filled before, may be stale, and must not keep what it reads.
     */
    private function bypassed(): bool
    {
        if (true !== $this->deferredEffects?->hasUncommittedWrites()) {
            return false;
        }
        $this->reset();

        return true;
    }

    #[\Override]
    public function hasRealms(): bool
    {
        if ($this->bypassed()) {
            return $this->managerRegistry->getRepository(Realm::class)->countBy([]) > 0;
        }

        return $this->hasRealms ??= $this->cached('realms_has_realms', 'PT2H', fn (): bool => $this->managerRegistry->getRepository(Realm::class)->countBy([]) > 0);
    }

    #[\Override]
    public function hasRealmsWithSerializationGroup(): bool
    {
        if ($this->bypassed()) {
            return $this->managerRegistry->getRepository(Realm::class)->countWithSerializationGroup() > 0;
        }

        return $this->hasRealmsWithSerializationGroup ??= $this->cached('realms_has_realms_with_serialization_group', 'PT2H', fn (): bool => $this->managerRegistry->getRepository(Realm::class)->countWithSerializationGroup() > 0);
    }

    #[\Override]
    public function reset(): void
    {
        $this->grantedRealms = null;
        $this->deniedRealms = null;
        $this->hasRealms = null;
        $this->hasRealmsWithSerializationGroup = null;
    }
}
