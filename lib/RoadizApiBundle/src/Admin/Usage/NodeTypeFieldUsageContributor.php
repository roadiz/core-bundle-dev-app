<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;

/**
 * `node_relations` usage group of any entity targeted by a `many-to-many` or `many-to-one`
 * node-type field (its `classname`): node-sources referencing it through these fields, of the
 * nodes the actor may read (chroot), in the fields it may view, as `{node, locale, title,
 * field}` sorted by field then node-source. Project entities (events, places…) get it without
 * code.
 *
 * Each field is followed through the Doctrine mapping of the generated node-source class: its
 * association, or the association to its proxy entity then the proxy `relation`.
 *
 * @internal
 */
final readonly class NodeTypeFieldUsageContributor implements AdminUsageContributorInterface
{
    private const array TYPES = [FieldType::MANY_TO_MANY_T, FieldType::MANY_TO_ONE_T];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUsageScope $scope,
        private AdminNodeRepository $nodeRepository,
        private DecoratedNodeTypes $nodeTypes,
        private NodeTypeClassLocator $classLocator,
        private ManagerRegistry $managerRegistry,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        foreach ($this->nodeTypes->all() as $nodeType) {
            foreach ($nodeType->getFields() as $field) {
                if ($field instanceof NodeTypeField && self::targets($field, $subject)) {
                    return true;
                }
            }
        }

        return false;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'node_relations';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Node-source relations';
    }

    /**
     * One count query per field, and one page query per field the page reaches.
     */
    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        $scope = $this->scope->nodeIds($this->adminAuthentication->getActor());
        $items = [];
        $total = 0;
        foreach ($this->scope->viewableFields($this->adminAuthentication->getActor(), fn (NodeTypeField $field) => self::targets($field, $subject)) as $field) {
            $sourceClass = $this->classLocator->getSourceEntityFullQualifiedClassName($field->getNodeType());
            $path = $this->path($sourceClass, $field);
            if (null === $path) {
                continue;
            }
            [$fieldItems, $fieldTotal] = $this->nodeRepository->findEntityFieldUsage(
                $sourceClass,
                $path,
                $subject,
                $scope,
                max(0, $offset - $total),
                $limit - \count($items),
            );
            foreach ($fieldItems as $item) {
                $items[] = [...$item, 'field' => $field->getName()];
            }
            $total += $fieldTotal;
        }

        return [$items, $total];
    }

    private static function targets(NodeTypeField $field, object $subject): bool
    {
        $class = $field->getDefaultValuesAsArray()['classname'] ?? null;

        return \in_array($field->getType(), self::TYPES, true)
            && \is_string($class)
            && '' !== $class
            && is_a($subject, ltrim($class, '\\'));
    }

    /**
     * Associations from the generated node-source class to the target entity, null when the class
     * or its mapping does not match the field (node-types not regenerated yet).
     *
     * @return non-empty-list<string>|null
     */
    private function path(string $sourceClass, NodeTypeField $field): ?array
    {
        $manager = class_exists($sourceClass) ? $this->managerRegistry->getManagerForClass($sourceClass) : null;
        if (null === $manager) {
            return null;
        }
        $metadata = $manager->getClassMetadata($sourceClass);
        $proxy = $field->getDefaultValuesAsArray()['proxy'] ?? null;
        // Same condition as the entity generator: a proxy entity holds the relation.
        if (\is_array($proxy) && !empty($proxy['classname'])) {
            $association = $field->getVarName().'Proxy';
            $relation = $proxy['relation'] ?? null;
            $proxyClass = $metadata->hasAssociation($association) ? $metadata->getAssociationTargetClass($association) : null;

            return \is_string($relation) && null !== $proxyClass && $manager->getClassMetadata($proxyClass)->hasAssociation($relation)
                ? [$association, $relation]
                : null;
        }

        return $metadata->hasAssociation($field->getVarName()) ? [$field->getVarName()] : null;
    }
}
