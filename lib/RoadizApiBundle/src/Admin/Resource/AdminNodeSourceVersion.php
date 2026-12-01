<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A recorded version of a node-source (`/api/admin/nodes/{id}/sources/{locale}/versions`).
 * `title`, `publishedAt` and `fields` are only read on the version item.
 */
final readonly class AdminNodeSourceVersion implements AdminResourceInterface
{
    /**
     * @param array<string, mixed>|null $fields
     */
    public function __construct(
        private NodesSources $source,
        /** Node id. */
        public int $node,
        public string $locale,
        public int $version,
        /** `create`, `update` or `remove`. */
        public string $action,
        public \DateTimeInterface $loggedAt,
        public ?string $username,
        /** Title at this version (null in collections). */
        public ?string $title,
        /** Publication date at this version (null in collections). */
        public ?\DateTime $publishedAt,
        /**
         * Node-type field values at this version, serialized as the node item fields and filtered
         * the same way. Only versioned fields are recorded: relations (nodes, documents, custom
         * forms, many-to-many, many-to-one) are not, and a field without any recorded value up to
         * this version (e.g. after a versions purge) is omitted. Null in collections.
         */
        public ?array $fields,
    ) {
    }

    /**
     * The node: versions are read with NodeVoter::READ.
     */
    #[\Override]
    #[Ignore]
    public function getEntity(): Node
    {
        return $this->source->getNode();
    }
}
