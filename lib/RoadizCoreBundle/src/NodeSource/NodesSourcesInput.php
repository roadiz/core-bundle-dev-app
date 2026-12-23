<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeSource;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;

/**
 * Node-source values to save, by field name: the base fields (BASE_FIELDS), then node-type field names.
 * Merge-patch: a missing key keeps its value, null clears it. Values are JSON values or their PHP form, see
 * NodeSourceFieldDenormalizer. Mutable, so that a form can be bound to it.
 */
final class NodesSourcesInput
{
    /**
     * Node-source columns, voted with NodeVoter::EDIT_BASE_CONTENT.
     */
    public const array BASE_FIELDS = ['title', 'publishedAt', 'unpublishedAt', 'metaTitle', 'metaDescription', 'noIndex'];

    /**
     * @param array<string, mixed> $values
     * @param bool                 $requiredOnSentFieldsOnly check `required` on the fields sent in $values only, not
     *                                                       on every field of the node-source (e.g. a form
     *                                                       editing a few base fields)
     */
    public function __construct(
        public array $values = [],
        public bool $requiredOnSentFieldsOnly = false,
    ) {
    }

    /**
     * The current base fields and node-type fields stored on the node-source itself: documents, nodes and
     * custom forms references are left out.
     */
    public static function fromNodeSource(NodesSources $source, NodeType $nodeType): self
    {
        $values = [
            'title' => $source->getTitle(),
            'publishedAt' => $source->getPublishedAt(),
            'unpublishedAt' => $source->getUnpublishedAt(),
            'metaTitle' => $source->getMetaTitle(),
            'metaDescription' => $source->getMetaDescription(),
            'noIndex' => $source->isNoIndex(),
        ];
        /** @var NodeTypeField $field */
        foreach ($nodeType->getFields() as $field) {
            if ((!$field->isVirtual() || $field->isManyToMany() || $field->isManyToOne()) && method_exists($source, $field->getGetterName())) {
                $value = $source->{$field->getGetterName()}();
                // By id: forms clone the objects they are given (by_reference: false), and an entity resetting its id
                // in __clone() would be shown, then saved, as an empty reference.
                $values[$field->getName()] = $field->isManyToOne() && $value instanceof PersistableInterface ? $value->getId() : $value;
            }
        }

        return new self($values);
    }
}
