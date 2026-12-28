<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Preview URL of an entity (`/api/admin/{resource}/{id}/preview-url`).
 *
 * @internal
 */
final readonly class AdminPreviewUrl implements AdminResourceInterface
{
    public function __construct(
        private object $subject,
        /** Id of the previewed entity. */
        public int|string $id,
        /**
         * Absolute URL of the entity in preview mode (`_preview=1`), carrying a preview JWT
         * (`token`) valid until `expiresAt`: open it in a new window, do not store it.
         */
        public string $url,
        /** Expiry of the preview JWT; null only when lexik issues tokens without expiration. */
        public ?\DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * Id as a string, bound to `{id}`: API Platform casts a UUID to an integer for `$id`, an integer or a string.
     */
    #[Ignore]
    public function getSubjectId(): string
    {
        return (string) $this->id;
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): object
    {
        return $this->subject;
    }
}
