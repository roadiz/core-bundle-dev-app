<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeTranslationState;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemInterface;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderInterface;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderLocator;
use RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface;
use RZ\Roadiz\CoreBundle\Node\NodeUpdater;
use RZ\Roadiz\CoreBundle\Node\PageBlockResolver;
use RZ\Roadiz\CoreBundle\Repository\CustomFormRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesDocumentsRepository;
use RZ\Roadiz\CoreBundle\Repository\NotPublishedNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Builds AdminNode resources. Node-source fields are read from the decorated node-type (as the
 * back-office forms), filtered by NodeTypeFieldVoter::VIEW and serialized according to their
 * type. Relations are read by the stateless repositories, never by the generated getters (which
 * only keep published nodes), as `{id, label, accessible}`: a node the user cannot read, unless
 * published, is opaque (`label: null, accessible: false`), as in the back-office explorer; so is
 * a document the user cannot read (AdminDocumentNormalizer).
 *
 * @internal
 */
final readonly class AdminNodeNormalizer
{
    /** Fields without a value of their own (children are listed with `?parent=`) or never exposed. */
    private const array SKIPPED_TYPES = [FieldType::CHILDREN_T, FieldType::PASSWORD_T, FieldType::USER_T];

    public function __construct(
        private DecoratedNodeTypes $nodeTypes,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NotPublishedNodeRepository $notPublishedNodeRepository,
        private CustomFormRepository $customFormRepository,
        private ExplorerProviderLocator $explorerProviderLocator,
        private NodesSourcesDocumentsRepository $nodesSourcesDocumentsRepository,
        private AdminDocumentNormalizer $documentNormalizer,
        private AdminTagReferences $tagReferences,
        private RealmNodeRepository $realmNodeRepository,
        private NodeAddresses $nodeAddresses,
        private PageBlockResolver $pageBlockResolver,
    ) {
    }

    /**
     * @param bool                                                                                                                                                                                                                                                                       $withFields       whether node-type fields are read (item only: relations cost queries)
     * @param list<string>|null                                                                                                                                                                                                                                                          $locales          locales of the node-sources to keep, null for all of them
     * @param list<array{id: int, nodeName: string, nodeType: string, title: string|null, titleLocale: string|null}>|null                                                                                                                                                                $ancestors        see ancestors(); given for
     *                                                                                                                                                                                                                                                                                                     the item only, which then also lists the tags
     * @param string|null                                                                                                                                                                                                                                                                $locale           locale of the tag labels, see tags()
     * @param array<string, string|null>|null                                                                                                                                                                                                                                            $addresses        see NodeAddresses, read here for the item only: give those of a list, loaded at once
     * @param array{addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>, total: int, redirections: list<array{action: string, id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>}|null $addressEffects   see AddressEffects
     * @param array<string, value-of<NodeTranslationState>>|null                                                                                                                                                                                                                         $translationState see translationStates(), read here for the item only: give those of a list, loaded at once
     * @param bool                                                                                                                                                                                                                                                                       $withTags         whether tags are listed without ancestors too
     */
    public function toResource(Node $node, bool $withFields, ?array $locales = null, ?array $ancestors = null, ?string $locale = null, ?array $addresses = null, ?array $addressEffects = null, ?array $translationState = null, bool $withTags = false): AdminNode
    {
        $parent = $node->getParent();

        return new AdminNode(
            $node,
            $node->getId() ?? throw new \LogicException('Only persisted nodes are exposed.'),
            $node->getNodeName(),
            $node->isDynamicNodeName(),
            $node->getNodeTypeName(),
            $node->getStatus()->getLabel(),
            $node->isVisible(),
            $node->isLocked(),
            $node->isShadow(),
            $node->isHome(),
            $node->getHideChildren(),
            $node->getChildrenOrder(),
            $node->getChildrenOrderDirection(),
            $node->getTtl(),
            $node->getPosition(),
            $parent instanceof Node && $this->authorizationChecker->isGranted(NodeVoter::READ, $parent) ? $parent->getId() : null,
            $node->getCreatedAt(),
            $node->getUpdatedAt(),
            $this->sources($node, $withFields, $locales),
            $ancestors,
            null !== $ancestors || $withTags ? $this->tags($node, $locale) : null,
            null !== $ancestors ? $this->attributeValues($node) : null,
            null !== $ancestors ? $this->realms($node) : null,
            null !== $ancestors ? NodeUpdater::stackTypeNames($node) : null,
            $this->website($node, $locales),
            $addresses ?? (null !== $ancestors ? $this->nodeAddresses->forNodes([$node])[(int) $node->getId()] : null),
            $translationState ?? (null !== $ancestors ? $this->translationStates([(int) $node->getId()])[(int) $node->getId()] ?? null : null),
            $addressEffects,
        );
    }

    /**
     * Whether a visitor finds each node-source at its address (NodePublication::WEBSITE), by locale.
     *
     * @param list<string>|null $locales locales to keep, null for all of them
     *
     * @return array<string, value-of<NodePublication::WEBSITE>>|null null without node-source
     */
    private function website(Node $node, ?array $locales): ?array
    {
        $reachable = $this->nodeTypes->get($node->getNodeTypeName())?->isReachable() ?? false;
        $website = [];
        foreach ($node->getNodeSources() as $source) {
            $locale = $source->getTranslation()->getLocale();
            if (null === $locales || \in_array($locale, $locales, true)) {
                $website[$locale] = NodePublication::website($source, $reachable);
            }
        }
        ksort($website);

        return [] !== $website ? $website : null;
    }

    /**
     * State of each node in every language, in one query whatever their number.
     *
     * @param list<int> $nodeIds
     *
     * @return array<int, array<string, value-of<NodeTranslationState>>> by locale by node id
     */
    public function translationStates(array $nodeIds): array
    {
        return array_map(
            fn (array $states) => array_map(fn (NodeTranslationState $state) => $state->value, $states),
            $this->pageBlockResolver->getTranslationStates($nodeIds),
        );
    }

    /**
     * Attribute values of a node by position, with their value in each translation having one (by locale).
     *
     * @return list<array{id: int, attribute: int|string|null, code: string|null, type: int, realm: int|string|null, values: array<string, mixed>}>
     */
    public function attributeValues(Node $node): array
    {
        $attributeValues = array_filter($node->getAttributeValues()->toArray(), fn (mixed $value) => $value instanceof AttributeValue);
        // Positions are renumbered on flush: the in-memory order may predate a move.
        usort($attributeValues, fn (AttributeValue $a, AttributeValue $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);

        return array_map(function (AttributeValue $attributeValue): array {
            $values = [];
            foreach ($attributeValue->getAttributeValueTranslations() as $translation) {
                $locale = $translation->getTranslation()?->getLocale();
                if (null !== $locale) {
                    $values[$locale] = self::scalarValue($translation->getValue());
                }
            }
            ksort($values);

            return [
                'id' => (int) $attributeValue->getId(),
                'attribute' => self::id($attributeValue->getAttribute()?->getId()),
                'code' => $attributeValue->getAttribute()?->getCode(),
                'type' => $attributeValue->getType(),
                'realm' => self::id($attributeValue->getRealm()?->getId()),
                'values' => $values,
            ];
        }, $attributeValues);
    }

    /**
     * Realms a node joined, inherited ones included, by realm node id.
     *
     * @return list<array{id: int, realm: int|string|null, name: string, inheritanceType: string}>
     */
    public function realms(Node $node): array
    {
        return array_map(fn (RealmNode $realmNode) => [
            'id' => (int) $realmNode->getId(),
            'realm' => self::id($realmNode->getRealm()->getId()),
            'name' => $realmNode->getRealm()->getName(),
            'inheritanceType' => $realmNode->getInheritanceType(),
        ], $this->realmNodeRepository->findByNode($node));
    }

    /**
     * Tags of a node the actor may read or attach (AdminTagReferences), in order. Label: the name in `$locale`, else in
     * the default translation, else the tag name.
     *
     * @return list<array{id: int, label: string, labelLocale: string|null}>
     */
    public function tags(Node $node, ?string $locale): array
    {
        $tags = [];
        foreach ($node->getTags() as $tag) {
            if (!$this->tagReferences->isAccessible($tag)) {
                continue;
            }
            $name = null !== $locale
                ? $tag->getTranslatedTags()->findFirst(fn (int $key, TagTranslation $translation) => $translation->getTranslation()->getLocale() === $locale)?->getName()
                : null;
            $tags[] = ['id' => (int) $tag->getId()] + (null !== $name && '' !== $name
                ? ['label' => $name, 'labelLocale' => $locale]
                : ['label' => AdminTag::nameOf($tag), 'labelLocale' => AdminTag::nameLocaleOf($tag)]);
        }

        return $tags;
    }

    /**
     * Ancestors of a node the actor may read (NodeVoter::READ), root first: the walk stops at the
     * first unreadable one, above the actor's chroot. Title in `$locale`, else in the default
     * translation, else null.
     *
     * @return list<array{id: int, nodeName: string, nodeType: string, title: string|null, titleLocale: string|null}>
     */
    public function ancestors(Node $node, ?string $locale): array
    {
        $ancestors = [];
        // ponytail: one query per ancestor (parent, then its node-sources); trees are shallow.
        for ($parent = $node->getParent(); $parent instanceof Node && $this->authorizationChecker->isGranted(NodeVoter::READ, $parent); $parent = $parent->getParent()) {
            $titles = [];
            foreach ($parent->getNodeSources() as $source) {
                $translation = $source->getTranslation();
                if (null === $source->getTitle()) {
                    continue;
                }
                $titles[$translation->getLocale()] = [$source->getTitle(), $translation->getLocale()];
                if ($translation->isDefaultTranslation()) {
                    $titles[''] = $titles[$translation->getLocale()];
                }
            }
            [$title, $titleLocale] = (null !== $locale ? $titles[$locale] ?? null : null) ?? $titles[''] ?? [null, null];
            $ancestors[] = [
                'id' => (int) $parent->getId(),
                'nodeName' => $parent->getNodeName(),
                'nodeType' => $parent->getNodeTypeName(),
                'title' => $title,
                'titleLocale' => $titleLocale,
            ];
        }

        return array_reverse($ancestors);
    }

    /**
     * Node-sources of a node, default translation first.
     *
     * @param bool              $withFields whether node-type fields are read (relations cost queries)
     * @param list<string>|null $locales    locales of the node-sources to keep, null for all of them
     *
     * @return list<AdminNodeSource>
     */
    public function sources(Node $node, bool $withFields, ?array $locales = null): array
    {
        $nodeType = $withFields ? $this->nodeTypes->get($node->getNodeTypeName()) : null;
        $sources = array_filter(
            $node->getNodeSources()->toArray(),
            fn (NodesSources $source) => null === $locales || \in_array($source->getTranslation()->getLocale(), $locales, true),
        );
        usort($sources, fn (NodesSources $a, NodesSources $b) => [!$a->getTranslation()->isDefaultTranslation(), $a->getTranslation()->getId()]
            <=> [!$b->getTranslation()->isDefaultTranslation(), $b->getTranslation()->getId()]);

        return array_map(fn (NodesSources $source) => $this->toSource($source, $withFields ? $this->normalizeFields($source, $nodeType) : null), $sources);
    }

    /**
     * The node-source item (`/api/admin/nodes/{id}/sources/{locale}`): its fields and URL aliases.
     *
     * @param array{addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>, total: int, redirections: list<array{action: string, id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>}|null $addressEffects see AddressEffects
     */
    public function source(NodesSources $source, ?array $addressEffects = null): AdminNodeSource
    {
        $aliases = array_map(
            fn (UrlAlias $alias) => ['id' => (int) $alias->getId(), 'alias' => $alias->getAlias()],
            $source->getUrlAliases()->toArray(),
        );
        usort($aliases, fn (array $a, array $b) => $a['id'] <=> $b['id']);

        return $this->toSource(
            $source,
            $this->normalizeFields($source, $this->nodeTypes->get($source->getNode()->getNodeTypeName())),
            $aliases,
            $addressEffects,
        );
    }

    /**
     * @param array<string, mixed>|null                                                                                                                                                                                                                                                  $fields
     * @param list<array{id: int, alias: string}>|null                                                                                                                                                                                                                                   $urlAliases
     * @param array{addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>, total: int, redirections: list<array{action: string, id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>}|null $addressEffects
     */
    private function toSource(NodesSources $source, ?array $fields, ?array $urlAliases = null, ?array $addressEffects = null): AdminNodeSource
    {
        return new AdminNodeSource(
            $source,
            (int) $source->getId(),
            (int) $source->getNode()->getId(),
            $source->getTranslation()->getLocale(),
            $source->getTitle(),
            $source->getPublishedAt(),
            $source->getUnpublishedAt(),
            $source->getMetaTitle(),
            $source->getMetaDescription(),
            $source->isNoIndex(),
            $fields,
            $urlAliases,
            $addressEffects,
        );
    }

    /**
     * Whether a node may be shown or picked as a reference: readable (chroot included), or
     * published (the back-office explorer lists published nodes anywhere).
     */
    public function isAccessible(Node $node): bool
    {
        return $node->isPublished() || $this->authorizationChecker->isGranted(NodeVoter::READ, $node);
    }

    /**
     * Node label: its title in the given translation (default: any), else its node name.
     */
    public function nodeLabel(Node $node, ?NodesSources $context = null): string
    {
        return $this->labelSource($node, $context)?->getTitle() ?? $node->getNodeName();
    }

    /**
     * Locale of nodeLabel(), null when it is the node name.
     */
    public function nodeLabelLocale(Node $node, ?NodesSources $context = null): ?string
    {
        $source = $this->labelSource($node, $context);

        return null !== $source?->getTitle() ? $source->getTranslation()->getLocale() : null;
    }

    private function labelSource(Node $node, ?NodesSources $context): ?NodesSources
    {
        foreach ($node->getNodeSources() as $source) {
            if (null === $context || $source->getTranslation()->getId() === $context->getTranslation()->getId()) {
                return $source;
            }
        }

        return null;
    }

    /**
     * Node-type field values of a node-source version, serialized and filtered as the current
     * fields. Fields absent from the recorded values (relations are not versioned) are omitted.
     *
     * @param array<string, mixed> $values versioned property values by property name
     *
     * @return array<string, mixed>
     */
    public function versionFields(NodesSources $source, array $values): array
    {
        return $this->normalizeFields($source, $this->nodeTypes->get($source->getNode()->getNodeTypeName()), $values);
    }

    /**
     * @param array<string, mixed>|null $values property values to read instead of the node-source
     *                                          ones (a version), fields without one being omitted
     *
     * @return array<string, mixed>
     */
    private function normalizeFields(NodesSources $source, ?NodeType $nodeType, ?array $values = null): array
    {
        $fields = [];
        foreach ($nodeType?->getFields() ?? [] as $field) {
            if (
                !$field instanceof NodeTypeField
                || \in_array($field->getType(), self::SKIPPED_TYPES, true)
                || (null !== $values && !\array_key_exists($field->getVarName(), $values))
                || !$this->authorizationChecker->isGranted(NodeTypeFieldVoter::VIEW, $field)
            ) {
                continue;
            }
            $value = fn (): mixed => null !== $values ? $values[$field->getVarName()] : $this->getValue($source, $field);

            $fields[$field->getName()] = match ($field->getType()) {
                FieldType::NODES_T => array_map(
                    fn (Node $node) => $this->nodeReference($node, $source),
                    $this->notPublishedNodeRepository->findByNodeAndField($source->getNode(), $field),
                ),
                FieldType::DOCUMENTS_T => array_map(
                    fn (NodesSourcesDocuments $usage) => $this->documentReference($usage, $source),
                    $this->nodesSourcesDocumentsRepository->findByNodesSourcesAndFieldName($source, $field->getName()),
                ),
                FieldType::CUSTOM_FORMS_T => array_map(
                    fn (CustomForm $customForm) => ['id' => $customForm->getId(), 'label' => $customForm->getDisplayName(), 'labelLocale' => null, 'accessible' => true],
                    $this->customFormRepository->findByNodeAndFieldName($source->getNode(), $field->getName()),
                ),
                FieldType::MANY_TO_MANY_T, FieldType::MANY_TO_ONE_T => $this->joinReferences($source, $field, $value()),
                FieldType::SINGLE_PROVIDER_T, FieldType::MULTI_PROVIDER_T => $this->providerReferences($source, $field, $value()),
                default => self::scalarValue($value()),
            };
        }

        return $fields;
    }

    /**
     * A document of a node-source field, opaque when not readable, with the hotspot and crop
     * alignment of the node-source.
     *
     * @return array{id: int|null, label: string|null, labelLocale: string|null, accessible: bool, hotspot: array<string, mixed>|null, imageCropAlignment: string|null}
     */
    private function documentReference(NodesSourcesDocuments $usage, NodesSources $source): array
    {
        $document = $usage->getDocument();

        return [
            ...($document instanceof Document
                ? $this->documentNormalizer->reference($document, $source->getTranslation()->getLocale())
                : ['id' => null, 'label' => null, 'labelLocale' => null, 'accessible' => false]),
            'hotspot' => $usage->getHotspot(),
            'imageCropAlignment' => $usage->getImageCropAlignment(),
        ];
    }

    private static function scalarValue(mixed $value): mixed
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : $value;
    }

    /**
     * @return array{id: int|string|null, label: string|null, labelLocale: string|null, accessible: bool}
     */
    private function nodeReference(Node $node, ?NodesSources $context = null): array
    {
        return $this->isAccessible($node)
            ? ['id' => $node->getId(), 'label' => $this->nodeLabel($node, $context), 'labelLocale' => $this->nodeLabelLocale($node, $context), 'accessible' => true]
            : ['id' => $node->getId(), 'label' => null, 'labelLocale' => null, 'accessible' => false];
    }

    /**
     * Many-to-many and many-to-one fields: labelled by the `displayable` method of the field
     * configuration.
     */
    private function joinReferences(NodesSources $source, NodeTypeField $field, mixed $value): mixed
    {
        $displayable = $field->getDefaultValuesAsArray()['displayable'] ?? null;
        $normalize = function (object $entity) use ($displayable, $source): array {
            if ($entity instanceof NodesSources) {
                $entity = $entity->getNode();
            }
            if ($entity instanceof Node) {
                return $this->nodeReference($entity, $source);
            }
            $label = \is_string($displayable) && method_exists($entity, $displayable) ? $entity->$displayable() : null;

            return [
                'id' => self::id(method_exists($entity, 'getId') ? $entity->getId() : null),
                'label' => \is_scalar($label) || $label instanceof \Stringable ? (string) $label : null,
                'labelLocale' => null,
                'accessible' => true,
            ];
        };

        if (FieldType::MANY_TO_ONE_T === $field->getType()) {
            return \is_object($value) ? $normalize($value) : null;
        }

        return \is_iterable($value) ? array_values(array_map($normalize, array_filter([...$value], is_object(...)))) : [];
    }

    /**
     * Provider fields store item ids: labelled by the provider, unless it requires a role the user
     * does not have (as the back-office explorer).
     */
    private function providerReferences(NodesSources $source, NodeTypeField $field, mixed $value): mixed
    {
        $ids = array_values(array_filter(\is_array($value) ? $value : [$value], fn (mixed $id) => \is_int($id) || (\is_string($id) && '' !== $id)));
        $single = FieldType::SINGLE_PROVIDER_T === $field->getType();
        $provider = $this->getProvider($field);

        if (null === $provider) {
            $references = [];
        } elseif ($provider instanceof RoleAwareExplorerProviderInterface && !$this->authorizationChecker->isGranted($provider->getRequiredRole())) {
            $references = array_map(fn (int|string $id) => ['id' => $id, 'label' => null, 'labelLocale' => null, 'accessible' => false], $ids);
        } else {
            $references = array_map(
                fn (ExplorerItemInterface $item) => $this->explorerItemReference($item, $source),
                array_filter($provider->getItemsById($ids), fn (mixed $item) => $item instanceof ExplorerItemInterface),
            );
        }

        return $single ? ($references[0] ?? null) : array_values($references);
    }

    /**
     * @return array{id: int|string|null, label: string|null, labelLocale: string|null, accessible: bool}
     */
    public function explorerItemReference(ExplorerItemInterface $item, ?NodesSources $context = null): array
    {
        $original = $item->getOriginal();
        if ($original instanceof NodesSources) {
            $original = $original->getNode();
        }
        if ($original instanceof Node && !$this->isAccessible($original)) {
            return ['id' => $original->getId(), 'label' => null, 'labelLocale' => null, 'accessible' => false];
        }

        return ['id' => self::id($item->getId()), 'label' => $item->getDisplayable(), 'labelLocale' => null, 'accessible' => true];
    }

    /**
     * Entity id as an integer or a string (UUID…).
     */
    public static function id(mixed $id): int|string|null
    {
        return match (true) {
            \is_int($id), \is_string($id) => $id,
            $id instanceof \Stringable => (string) $id,
            default => null,
        };
    }

    /**
     * Explorer provider of a provider field (`classname` of its configuration), null when misconfigured.
     */
    public function getProvider(NodeTypeField $field): ?ExplorerProviderInterface
    {
        $class = $field->getDefaultValuesAsArray()['classname'] ?? null;
        $class = \is_string($class) ? ExplorerProviderLocator::resolveClass($class) : '';
        if (!class_exists($class) || !is_a($class, ExplorerProviderInterface::class, true)) {
            return null;
        }

        return $this->explorerProviderLocator->getProvider($class);
    }

    private function getValue(NodesSources $source, NodeTypeField $field): mixed
    {
        $getter = $field->getGetterName();

        return method_exists($source, $getter) ? $source->$getter() : null;
    }
}
