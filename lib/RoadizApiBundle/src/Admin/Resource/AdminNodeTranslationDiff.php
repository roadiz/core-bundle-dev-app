<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * The state of each node-type field between two node-sources of a node
 * (`/api/admin/nodes/{id}/translation_diff?from=&to=`).
 *
 * @internal
 */
final readonly class AdminNodeTranslationDiff implements AdminResourceInterface
{
    /**
     * @param array{locale: string, nodeSource: int, title: string|null, updatedAt: \DateTimeInterface|null} $from
     * @param array{locale: string, nodeSource: int, title: string|null, updatedAt: \DateTimeInterface|null} $to
     * @param list<array{name: string, type: string, translatable: bool, state: string}>                     $fields
     */
    public function __construct(
        private Node $node,
        /** Node id. */
        public int $id,
        /**
         * Node-source of `from`: `locale`, `nodeSource` id, `title` and `updatedAt`, the date of its
         * latest version (null without recorded version).
         */
        public array $from,
        /** Node-source of `to`, as `from`. */
        public array $to,
        /**
         * Node-type fields the user may view, in node-type order: `name`, `type`, `translatable`
         * and `state`: `empty` (in both), `emptyFrom`, `emptyTo`, `different` or `identical`
         * (filled with the same value: likely untranslated when `translatable`).
         */
        public array $fields,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Node
    {
        return $this->node;
    }
}
