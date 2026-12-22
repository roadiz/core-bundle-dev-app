<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Schema of a node-type (`/api/admin/node_types/{name}`), decorators applied, with the fields
 * the current user may view (NodeTypeFieldVoter::VIEW). Lets a client validate node-source
 * bodies at runtime.
 *
 * @internal
 */
final readonly class AdminNodeType implements AdminResourceInterface
{
    /**
     * @param list<string>|null        $allowedChildren
     * @param list<AdminNodeTypeField> $fields
     */
    public function __construct(
        private NodeType $nodeType,
        /** Node-type name (identifier), e.g. `Page`. */
        public string $name,
        public string $displayName,
        public ?string $description,
        public ?string $color,
        /** Whether nodes of this type are shown in the back-office tree. */
        public bool $visible,
        /** Visibility of the new nodes of this type created without an explicit one. */
        public bool $nodesVisibleByDefault,
        /**
         * Node-type names allowed for the children of the nodes of this type, besides the parent stack
         * types: null for no rule, empty for no children.
         */
        public ?array $allowedChildren,
        /** Whether nodes of this type have a publication date. */
        public bool $publishable,
        /** Whether nodes of this type have their own URL. */
        public bool $reachable,
        /** Whether children of nodes of this type are hidden from the tree. */
        public bool $hidingNodes,
        /** Whether non-reachable children of nodes of this type are hidden from the tree. */
        public bool $hidingNonReachableNodes,
        public bool $highlighted,
        /** Whether nodes of this type are indexed by the search engine. */
        public bool $searchable,
        /** Whether nodes of this type accept attributes. */
        public bool $attributable,
        /** Default HTTP cache time-to-live of the nodes of this type, in minutes. */
        public int $defaultTtl,
        /** Fields of the node-sources of this type, in their editing order. */
        #[ApiProperty(genId: false)]
        public array $fields,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): NodeType
    {
        return $this->nodeType;
    }
}
