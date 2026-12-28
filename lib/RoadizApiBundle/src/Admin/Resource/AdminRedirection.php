<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Redirection;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An HTTP redirection (`/api/admin/redirections`), from a path to a node-source or to a URI.
 *
 * @internal
 */
final readonly class AdminRedirection implements AdminResourceInterface
{
    /**
     * @param array{id: int, node: int|null, locale: string|null, label: string|null, accessible: bool}|null $redirectNodeSource
     */
    public function __construct(
        private Redirection $redirection,
        public int $id,
        /** Path redirected, unique. */
        public string $query,
        /** Target URI, when the redirection points to no node-source. */
        public ?string $redirectUri,
        /** HTTP status: 301 (permanent) or 302 (temporary). */
        public int $type,
        /**
         * Target node-source, as `{id, node, locale, label, accessible}`: `node`, `locale` and `label` are null when
         * the user may not read its node (NodeVoter::READ).
         */
        public ?array $redirectNodeSource,
        /** Number of times the redirection was followed, not part of the ETag. */
        public int $useCount,
        public ?\DateTime $createdAt,
        /** Also changed each time the redirection is followed, not part of the ETag. */
        public ?\DateTime $updatedAt,
    ) {
    }

    /**
     * @param bool $targetReadable whether the user may read the node of the target node-source
     */
    public static function fromEntity(Redirection $redirection, bool $targetReadable): self
    {
        $source = $redirection->getRedirectNodeSource();

        return new self(
            $redirection,
            $redirection->getId() ?? throw new \LogicException('Only persisted redirections are exposed.'),
            $redirection->getQuery(),
            $redirection->getRedirectUri(),
            $redirection->getType(),
            null === $source ? null : [
                'id' => (int) $source->getId(),
                'node' => $targetReadable ? (int) $source->getNode()->getId() : null,
                'locale' => $targetReadable ? $source->getTranslation()->getLocale() : null,
                'label' => $targetReadable ? ($source->getTitle() ?: $source->getNode()->getNodeName()) : null,
                'accessible' => $targetReadable,
            ],
            $redirection->getUseCount(),
            $redirection->getCreatedAt(),
            $redirection->getUpdatedAt(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Redirection
    {
        return $this->redirection;
    }
}
