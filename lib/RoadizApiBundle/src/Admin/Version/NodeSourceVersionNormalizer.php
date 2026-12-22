<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Version;

use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;

/**
 * Version data of a node-source: `title`, `publishedAt`, `unpublishedAt` and the node-type `fields`, serialized and
 * filtered (NodeTypeFieldVoter::VIEW) as the node item fields. Relations are not versioned.
 *
 * @internal
 */
final readonly class NodeSourceVersionNormalizer implements AdminVersionNormalizerInterface
{
    public function __construct(
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof NodesSources;
    }

    #[\Override]
    public function normalize(object $subject, array $data): array
    {
        \assert($subject instanceof NodesSources);
        $title = $data['title'] ?? null;
        $publishedAt = $data['publishedAt'] ?? null;
        $unpublishedAt = $data['unpublishedAt'] ?? null;

        return [
            'title' => \is_string($title) ? $title : null,
            'publishedAt' => $publishedAt instanceof \DateTimeInterface ? $publishedAt : null,
            'unpublishedAt' => $unpublishedAt instanceof \DateTimeInterface ? $unpublishedAt : null,
            'fields' => $this->normalizer->versionFields($subject, $data),
        ];
    }
}
