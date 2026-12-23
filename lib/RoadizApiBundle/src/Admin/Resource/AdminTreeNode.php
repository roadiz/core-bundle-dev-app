<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A node of the tree (`/api/admin/tree`, `/api/admin/nodes/{id}/tree`,
 * `/api/admin/nodes/{id}/children`) with its first children, down to the requested depth.
 *
 * @internal
 */
final readonly class AdminTreeNode implements AdminResourceInterface
{
    /**
     * @param list<AdminNodeSource>      $sources
     * @param list<string>               $proposedChildTypes
     * @param list<AdminTreeNode>|null   $children
     * @param array<string, string|null> $addresses
     */
    public function __construct(
        private Node $node,
        public int $id,
        public string $nodeName,
        /** Node-type name, see `/api/admin/node_types/{name}`. */
        public string $nodeType,
        /** `draft`, `pending`, `published`, `archived` or `deleted`. */
        public string $status,
        /** Whether the node is shown in menus and listings. */
        public bool $visible,
        /** Position among its siblings. */
        public float $position,
        /** Translations of the node (locale and title), default translation first; `fields` is always null. */
        #[ApiProperty(readableLink: true)]
        public array $sources,
        /** Number of children the user may read (deleted nodes excluded). */
        public int $childrenCount,
        /**
         * Node-types proposed for children, as a hint (not enforced): defaults of the node-type
         * `children-nodes` fields, then the node stack types, `allowedChildren` not applied (see
         * `creatable` in `/api/admin/capabilities?node=`). Empty when nothing is proposed.
         */
        public array $proposedChildTypes,
        /**
         * First readable children (deleted nodes excluded), at most `childrenPerPage`, sorted by
         * position then id. Null when not loaded: the requested depth is reached, or the node
         * hides its children from the back-office tree.
         */
        #[ApiProperty(readableLink: true)]
        public ?array $children,
        /**
         * Next page of the children (`/api/admin/nodes/{id}/children?page=&itemsPerPage=`): page 1
         * when `children` is null, page 2 when `children` is truncated. Null when every child is
         * loaded (or there is none): non-null means the children level is partial.
         */
        public ?string $childrenNext,
        /** Address by locale whatever the status, null when not reachable, as in `/api/admin/nodes/{id}`. */
        public array $addresses,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Node
    {
        return $this->node;
    }
}
