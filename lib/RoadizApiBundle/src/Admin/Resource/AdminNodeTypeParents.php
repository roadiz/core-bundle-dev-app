<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\NodeType;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Where nodes of a node-type may be created (`/api/admin/node_types/{name}/parents`): the
 * node-types proposing it for their children, as the back-office tree, and the root.
 *
 * @internal
 */
final readonly class AdminNodeTypeParents implements AdminResourceInterface
{
    /**
     * @param list<string> $parents
     */
    public function __construct(
        private NodeType $nodeType,
        /** Node-type name (identifier), e.g. `Page`. */
        public string $name,
        /**
         * Names of the node-types proposing this one in a `children-nodes` field the user may view
         * and allowing it (`allowedChildren`), sorted by name. Stack types of single nodes are not listed.
         */
        public array $parents,
        /** Whether the user may create a node at the root (CREATE_AT_ROOT), false for a read-only token. */
        public bool $root,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): NodeType
    {
        return $this->nodeType;
    }
}
