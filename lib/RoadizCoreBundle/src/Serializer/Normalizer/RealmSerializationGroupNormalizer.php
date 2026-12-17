<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Serializer\Normalizer;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RealmVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Stopwatch\Stopwatch;

final class RealmSerializationGroupNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /**
     * Holds the object id of the node-source being normalized: nested node-sources
     * share the context and must be evaluated for their own realms.
     */
    private const ALREADY_CALLED = 'REALM_SERIALIZER_NORMALIZER_ALREADY_CALLED';
    /**
     * Serialization groups granted to the node-source being normalized, to be taken
     * back from the context of its nested node-sources.
     */
    private const GRANTED_GROUPS = 'REALM_SERIALIZER_NORMALIZER_GRANTED_GROUPS';

    public function __construct(
        private readonly Security $security,
        private readonly RealmResolver $realmResolver,
        private readonly Stopwatch $stopwatch,
    ) {
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if (!$data instanceof NodesSources) {
            return false;
        }
        // Make sure we're not called twice for the same node-source
        if (($context[self::ALREADY_CALLED] ?? null) === spl_object_id($data)) {
            return false;
        }

        return $this->realmResolver->hasRealmsWithSerializationGroup();
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            '*' => false,
        ];
    }

    /**
     * @return array|string|int|float|bool|\ArrayObject|null
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): mixed
    {
        $this->stopwatch->start('realm-serialization-group-normalizer', 'serializer');
        $incomingGroups = array_values((array) ($context['groups'] ?? []));
        $groups = array_values(array_diff($incomingGroups, $context[self::GRANTED_GROUPS] ?? []));
        $grantedGroups = [];
        foreach ($this->getAuthorizedRealmsForObject($object) as $realm) {
            $group = $realm->getSerializationGroup();
            if (!empty($group) && !\in_array($group, $groups, true)) {
                $groups[] = $grantedGroups[] = $group;
            }
        }

        if ([] === $groups) {
            unset($context['groups']);
        } else {
            $context['groups'] = $groups;
        }
        /*
         * The serializer caches allowed attributes by cache_key, which a child context inherits from
         * its parent: once groups change, it must be computed again from them. Markers below must not
         * be part of it, or every node-source would get its own key.
         */
        if ($groups !== $incomingGroups && false !== ($context['cache_key'] ?? null)) {
            unset($context['cache_key']);
        }
        $context[AbstractObjectNormalizer::EXCLUDE_FROM_CACHE_KEY] = array_values(array_unique([
            // AbstractObjectNormalizer default exclusion (protected CIRCULAR_REFERENCE_LIMIT_COUNTERS)
            ...($context[AbstractObjectNormalizer::EXCLUDE_FROM_CACHE_KEY] ?? ['circular_reference_limit_counters']),
            self::ALREADY_CALLED,
            self::GRANTED_GROUPS,
        ]));
        $context[self::GRANTED_GROUPS] = $grantedGroups;
        $context[self::ALREADY_CALLED] = spl_object_id($object);
        $this->stopwatch->stop('realm-serialization-group-normalizer');

        return $this->normalizer->normalize($object, $format, $context);
    }

    /**
     * @return RealmInterface[]
     */
    private function getAuthorizedRealmsForObject(NodesSources $object): array
    {
        $realms = $this->realmResolver->getRealmsWithSerializationGroup($object->getNode());

        return array_filter($realms, function (RealmInterface $realm) {
            return $this->security->isGranted(RealmVoter::READ, $realm);
        });
    }
}
