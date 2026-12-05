<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Realm;

use Doctrine\Persistence\ManagerRegistry;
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
 * Shared cache entries are tagged with CACHE_TAG, invalidated whenever a realm changes.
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
        $decisions = $this->cache->get('realms_decisions_'.$this->getTokenCacheKey(), function (ItemInterface $item): array {
            $item->tag(self::CACHE_TAG);
            $item->expiresAfter(new \DateInterval('PT1H'));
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

        $this->grantedRealms = $granted;
        $this->deniedRealms = $denied;

        return ['granted' => $granted, 'denied' => $denied];
    }

    #[\Override]
    public function getGrantedRealms(): array
    {
        return $this->grantedRealms ?? $this->resolveRealms()['granted'];
    }

    #[\Override]
    public function getDeniedRealms(): array
    {
        return $this->deniedRealms ?? $this->resolveRealms()['denied'];
    }

    #[\Override]
    public function hasRealms(): bool
    {
        if (null !== $this->hasRealms) {
            return $this->hasRealms;
        }

        return $this->hasRealms = $this->cache->get('realms_has_realms', function (ItemInterface $item): bool {
            $item->tag(self::CACHE_TAG);
            $item->expiresAfter(new \DateInterval('PT2H'));

            return $this->managerRegistry->getRepository(Realm::class)->countBy([]) > 0;
        });
    }

    #[\Override]
    public function hasRealmsWithSerializationGroup(): bool
    {
        if (null !== $this->hasRealmsWithSerializationGroup) {
            return $this->hasRealmsWithSerializationGroup;
        }

        return $this->hasRealmsWithSerializationGroup = $this->cache->get('realms_has_realms_with_serialization_group', function (ItemInterface $item): bool {
            $item->tag(self::CACHE_TAG);
            $item->expiresAfter(new \DateInterval('PT2H'));

            return $this->managerRegistry->getRepository(Realm::class)->countWithSerializationGroup() > 0;
        });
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
