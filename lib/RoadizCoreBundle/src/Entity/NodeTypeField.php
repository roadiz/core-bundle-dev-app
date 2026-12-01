<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Entity;

use RZ\Roadiz\Contracts\NodeType\NodeTypeFieldInterface;
use RZ\Roadiz\Contracts\NodeType\NodeTypeInterface;
use RZ\Roadiz\Contracts\NodeType\SerializableInterface;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Form\Constraint as RoadizAssert;
use Symfony\Component\Serializer\Attribute as Serializer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * NodeTypeField entities are used to create NodeTypes with
 * custom data structure.
 */
#[RoadizAssert\NodeTypeField]
final class NodeTypeField extends AbstractField implements NodeTypeFieldInterface, SerializableInterface
{
    #[Serializer\Groups(['node_type', 'node_type:import', 'setting']),
        Assert\Length(max: 50),
        RoadizAssert\NonSqlReservedWord(),
        RoadizAssert\NodeSourceReservedName(),
        RoadizAssert\SimpleLatinString()]
    protected string $name;

    /**
     * If current field data should be the same over translations or not.
     */
    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $universal = false;

    /**
     * Exclude current field from full-text search engines.
     */
    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $excludeFromSearch = false;

    /**
     * Exclude current field from machine translation.
     */
    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $excludeFromTranslation = false;

    #[Serializer\Ignore]
    private NodeTypeInterface $nodeType;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private ?string $serializationExclusionExpression = null;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private ?array $serializationGroups = null;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private ?array $normalizationContext = null;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private ?int $serializationMaxDepth = null;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $excludedFromSerialization = false;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private ?int $minLength = null;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private ?int $maxLength = null;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $indexed = false;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $visible = true;

    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $required = false;

    /**
     * Use this field content as a fallback for the node-source meta-description
     * when it is left empty. At most one field per node-type can be flagged.
     */
    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $metaDescriptionFallback = false;

    /**
     * Use the first document of this field as the node-source share-image
     * (Open Graph / social image). Only documents fields can be flagged and at
     * most one field per node-type can be flagged.
     */
    #[Serializer\Groups(['node_type', 'node_type:import']),]
    private bool $shareImage = false;

    #[Serializer\Groups(['node_type'])]
    #[\Override]
    public function getNodeTypeName(): string
    {
        return $this->getNodeType()->getName();
    }

    public function getNodeType(): NodeTypeInterface
    {
        return $this->nodeType;
    }

    public function setNodeType(NodeTypeInterface $nodeType): NodeTypeField
    {
        $this->nodeType = $nodeType;

        return $this;
    }

    #[\Override]
    public function getMinLength(): ?int
    {
        return $this->minLength;
    }

    public function setMinLength(?int $minLength): NodeTypeField
    {
        $this->minLength = $minLength;

        return $this;
    }

    #[\Override]
    public function getMaxLength(): ?int
    {
        return $this->maxLength;
    }

    public function setMaxLength(?int $maxLength): NodeTypeField
    {
        $this->maxLength = $maxLength;

        return $this;
    }

    /**
     * Tell if current field can be searched and indexed in a Search engine server.
     */
    #[\Override]
    public function isSearchable(): bool
    {
        return !$this->excludeFromSearch && in_array($this->getType(), FieldType::searchableTypes());
    }

    #[Serializer\Ignore]
    public function getOneLineSummary(): string
    {
        return $this->getId().' — '.$this->getLabel().' ['.$this->getName().']'.
        ' - '.$this->getTypeName().
        ($this->isIndexed() ? ' - indexed' : '').
        (!$this->isVisible() ? ' - hidden' : '').PHP_EOL;
    }

    /**
     * @return bool $isIndexed
     */
    #[\Override]
    public function isIndexed(): bool
    {
        // JSON types cannot be indexed
        return $this->indexed && 'json' !== $this->getDoctrineType();
    }

    public function setIndexed(bool $indexed): NodeTypeField
    {
        $this->indexed = $indexed;

        return $this;
    }

    #[\Override]
    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function setVisible(bool $visible): NodeTypeField
    {
        $this->visible = $visible;

        return $this;
    }

    #[\Override]
    public function isUniversal(): bool
    {
        return $this->universal;
    }

    /**
     * @see Same as isUniversal
     */
    public function getUniversal(): bool
    {
        return $this->universal;
    }

    public function setUniversal(bool $universal): NodeTypeField
    {
        $this->universal = $universal;

        return $this;
    }

    public function isExcludedFromSearch(): bool
    {
        return $this->getExcludeFromSearch();
    }

    public function getExcludeFromSearch(): bool
    {
        return $this->excludeFromSearch;
    }

    public function isExcludeFromSearch(): bool
    {
        return $this->getExcludeFromSearch();
    }

    public function setExcludeFromSearch(bool $excludeFromSearch): NodeTypeField
    {
        $this->excludeFromSearch = $excludeFromSearch;

        return $this;
    }

    /**
     * Whether the field value differs per translation: not universal and of a translatable type
     * (FieldType::translatableTypes()). Read it on a decorated node-type (DecoratedNodeTypes), as
     * decorators may change `universal`.
     *
     * `excludeFromTranslation` is unrelated: it only excludes the field from automatic translation.
     */
    #[Serializer\Ignore]
    public function isTranslatable(): bool
    {
        return !$this->isUniversal() && \in_array($this->getType(), FieldType::translatableTypes(), true);
    }

    public function isExcludedFromTranslation(): bool
    {
        return $this->excludeFromTranslation;
    }

    public function getExcludeFromTranslation(): bool
    {
        return $this->excludeFromTranslation;
    }

    public function setExcludeFromTranslation(bool $excludeFromTranslation): NodeTypeField
    {
        $this->excludeFromTranslation = $excludeFromTranslation;

        return $this;
    }

    #[\Override]
    public function getSerializationExclusionExpression(): ?string
    {
        return $this->serializationExclusionExpression;
    }

    public function setSerializationExclusionExpression(?string $serializationExclusionExpression): NodeTypeField
    {
        $this->serializationExclusionExpression = $serializationExclusionExpression;

        return $this;
    }

    #[\Override]
    public function getSerializationGroups(): array
    {
        return array_filter($this->serializationGroups ?? []);
    }

    public function setSerializationGroups(?array $serializationGroups): NodeTypeField
    {
        $this->serializationGroups = $serializationGroups;
        if (null !== $this->serializationGroups) {
            $this->serializationGroups = array_filter($this->serializationGroups);
        }
        if (empty($this->serializationGroups)) {
            $this->serializationGroups = null;
        }

        return $this;
    }

    #[\Override]
    public function getSerializationMaxDepth(): ?int
    {
        return $this->serializationMaxDepth;
    }

    public function setSerializationMaxDepth(?int $serializationMaxDepth): NodeTypeField
    {
        $this->serializationMaxDepth = $serializationMaxDepth;

        return $this;
    }

    #[\Override]
    public function isExcludedFromSerialization(): bool
    {
        return $this->excludedFromSerialization;
    }

    public function setExcludedFromSerialization(bool $excludedFromSerialization): NodeTypeField
    {
        $this->excludedFromSerialization = $excludedFromSerialization;

        return $this;
    }

    #[\Override]
    public function isRequired(): bool
    {
        return $this->required;
    }

    public function setRequired(bool $required): NodeTypeField
    {
        $this->required = $required;

        return $this;
    }

    /**
     * Tells if current field content should feed the node-source meta-description
     * when it is left empty.
     */
    public function isMetaDescriptionFallback(): bool
    {
        return $this->metaDescriptionFallback;
    }

    public function setMetaDescriptionFallback(bool $metaDescriptionFallback): NodeTypeField
    {
        $this->metaDescriptionFallback = $metaDescriptionFallback;

        return $this;
    }

    /**
     * Tells if the first document of current field should feed the node-source
     * share-image (Open Graph / social image).
     */
    public function isShareImage(): bool
    {
        return $this->shareImage;
    }

    public function setShareImage(bool $shareImage): NodeTypeField
    {
        $this->shareImage = $shareImage;

        return $this;
    }

    public function getNormalizationContext(): ?array
    {
        return $this->normalizationContext;
    }

    public function setNormalizationContext(?array $normalizationContext): NodeTypeField
    {
        $this->normalizationContext = $normalizationContext;

        return $this;
    }

    #[Serializer\Ignore]
    public function getNormalizationContextGroups(): array
    {
        return $this->normalizationContext['groups'] ?? [];
    }

    #[Serializer\Ignore]
    public function setNormalizationContextGroups(?array $normalizationContextGroups): NodeTypeField
    {
        if (null === $normalizationContextGroups) {
            $this->normalizationContext = null;
        }
        $this->normalizationContext['groups'] = $normalizationContextGroups;

        return $this;
    }
}
