<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;

/**
 * A node of a subtree export (`/api/admin/nodes/{id}/export`): the node item (AdminNode, with
 * its node-type fields) and its children, down to the requested depth.
 *
 * @internal
 */
final readonly class AdminNodeExport extends AdminNode
{
    /**
     * @param list<AdminNodeExport>|null $children
     */
    public function __construct(
        AdminNode $node,
        /**
         * Readable children (deleted nodes excluded), sorted by position then id, children hidden
         * from the back-office tree (stacks) included. Null when the requested depth is reached.
         */
        #[ApiProperty(readableLink: true)]
        public ?array $children,
    ) {
        parent::__construct(
            $node->getEntity(),
            $node->id,
            $node->nodeName,
            $node->dynamicNodeName,
            $node->nodeType,
            $node->status,
            $node->visible,
            $node->locked,
            $node->shadow,
            $node->home,
            $node->hideChildren,
            $node->childrenOrder,
            $node->childrenOrderDirection,
            $node->ttl,
            $node->position,
            $node->parent,
            $node->createdAt,
            $node->updatedAt,
            $node->sources,
        );
    }
}
