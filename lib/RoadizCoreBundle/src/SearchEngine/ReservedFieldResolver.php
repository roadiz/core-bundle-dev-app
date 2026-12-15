<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A node-type field whose serialization groups replace the default ones is only serialized
 * with one of them. When all of them are realm serialization groups, only
 * RealmSerializationGroupNormalizer adds them, for users granted a realm attached to the
 * serialized node-source (or to the one aggregating it). Search results and their
 * highlighting do not follow serialization groups: such fields are never indexed, whatever
 * node-source holds them.
 *
 * Only fields holding realm groups exclusively are reserved: a field also holding a group
 * that is neither a realm group nor used by any API context (e.g. `realm_a` and
 * `premium_extra`) is only served to realm members, yet it is indexed. Deleting a realm or
 * renaming its group makes the fields holding only its former group indexable again (the
 * API serves them to nobody then). Realm changes reindex the affected node-types; changing
 * the serialization groups of a node-type field requires running `solr:reindex`.
 *
 * Realm groups are memoized for the lifetime of this instance only: ResetInterface clears
 * them between requests and messages.
 */
final class ReservedFieldResolver implements ResetInterface
{
    /**
     * @var array<string, true>|null
     */
    private ?array $realmGroups = null;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly NodeTypes $nodeTypesBag,
    ) {
    }

    public function isReserved(NodeTypeField $field): bool
    {
        $groups = $field->getSerializationGroups();
        if ([] === $groups) {
            return false;
        }
        $realmGroups = $this->getRealmGroups();
        foreach ($groups as $group) {
            if (!isset($realmGroups[$this->normalize($group)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string|null> $groups
     *
     * @return array<string> names of the node-types having a field that holds one of these groups
     */
    public function getNodeTypeNamesHoldingGroups(array $groups): array
    {
        $groups = array_flip(array_filter(array_map(fn (?string $group) => $this->normalize((string) $group), $groups)));
        if ([] === $groups) {
            return [];
        }
        $names = [];
        foreach ($this->nodeTypesBag->all() as $nodeType) {
            foreach ($nodeType->getFields() as $field) {
                foreach ($field->getSerializationGroups() as $group) {
                    if (isset($groups[$this->normalize($group)])) {
                        $names[] = $nodeType->getName();
                        continue 3;
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    public function reset(): void
    {
        $this->realmGroups = null;
    }

    /**
     * @return array<string, true>
     */
    private function getRealmGroups(): array
    {
        if (null !== $this->realmGroups) {
            return $this->realmGroups;
        }
        /** @var RealmRepository $repository */
        $repository = $this->managerRegistry->getRepository(Realm::class);
        $groups = array_filter(array_map($this->normalize(...), $repository->findSerializationGroups()));

        return $this->realmGroups = array_fill_keys($groups, true);
    }

    /**
     * Same normalization as generated entities serialization groups, case-insensitive.
     */
    private function normalize(string $group): string
    {
        return strtolower(trim((string) preg_replace('/[^A-Za-z0-9]++/', '_', $group), '_'));
    }
}
