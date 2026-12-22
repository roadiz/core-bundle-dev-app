<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Preview URL of a node-source (`/api/admin/node_sources/{id}/preview-url`).
 *
 * @internal
 */
final readonly class AdminPreviewUrl implements AdminResourceInterface
{
    public function __construct(
        private NodesSources $nodesSources,
        /** Node-source id. */
        public int $id,
        /**
         * Absolute URL of the node-source in preview mode (`_preview=1`), carrying a preview JWT
         * (`token`) valid until `expiresAt`: open it in a new window, do not store it.
         */
        public string $url,
        /** Expiry of the preview JWT; null only when lexik issues tokens without expiration. */
        public ?\DateTimeImmutable $expiresAt,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): NodesSources
    {
        return $this->nodesSources;
    }
}
