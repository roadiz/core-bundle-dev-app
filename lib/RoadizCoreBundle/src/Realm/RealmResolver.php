<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Realm;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RealmVoter;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Shared cache entries are tagged with CACHE_TAG, invalidated whenever a realm changes.
 */
final class RealmResolver implements RealmResolverInterface
{
    public const CACHE_TAG = 'realms';

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly Security $security,
        private readonly TagAwareCacheInterface $cache
    ) {
    }

    public function getRealms(?Node $node): array
    {
        if (null === $node) {
            return [];
        }
        return $this->managerRegistry->getRepository(Realm::class)->findByNode($node);
    }

    public function getRealmsWithSerializationGroup(?Node $node): array
    {
        if (null === $node) {
            return [];
        }
        return $this->managerRegistry->getRepository(Realm::class)->findByNodeWithSerializationGroup($node);
    }

    public function isGranted(RealmInterface $realm): bool
    {
        return $this->security->isGranted(RealmVoter::READ, $realm);
    }

    public function denyUnlessGranted(RealmInterface $realm): void
    {
        if (!$this->isGranted($realm)) {
            throw new UnauthorizedHttpException(
                $realm->getChallenge(),
                'WebResponse was denied by Realm authorization, check Www-Authenticate header'
            );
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
        $decisions = $this->cache->get(
            'realms_decisions_' . $this->getTokenCacheKey(),
            function (ItemInterface $item): array {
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
            }
        );

        ['granted' => $granted, 'denied' => $denied, 'password' => $passwordRealms] = $decisions;
        foreach ($passwordRealms as $realm) {
            if ($this->isGranted($realm)) {
                $granted[] = $realm;
            } else {
                $denied[] = $realm;
            }
        }

        return ['granted' => $granted, 'denied' => $denied];
    }

    public function getGrantedRealms(): array
    {
        return $this->resolveRealms()['granted'];
    }

    public function getDeniedRealms(): array
    {
        return $this->resolveRealms()['denied'];
    }

    public function hasRealms(): bool
    {
        return $this->cache->get('realms_has_realms', function (ItemInterface $item): bool {
            $item->tag(self::CACHE_TAG);
            $item->expiresAfter(new \DateInterval('PT2H'));

            return $this->managerRegistry->getRepository(Realm::class)->countBy([]) > 0;
        });
    }

    public function hasRealmsWithSerializationGroup(): bool
    {
        return $this->cache->get('realms_has_realms_with_serialization_group', function (ItemInterface $item): bool {
            $item->tag(self::CACHE_TAG);
            $item->expiresAfter(new \DateInterval('PT2H'));

            return $this->managerRegistry->getRepository(Realm::class)->countWithSerializationGroup() > 0;
        });
    }
}
