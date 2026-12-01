<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A recorded version (Gedmo loggable entry) of an entity (`/api/admin/{resource}/{id}/versions`).
 * `data` is only read on the version item.
 */
final readonly class AdminVersion implements AdminResourceInterface
{
    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(
        private object $subject,
        private string $subjectId,
        public int $version,
        /** `create`, `update` or `remove`. */
        public string $action,
        public \DateTimeInterface $loggedAt,
        public ?string $username,
        /**
         * Values at this version, replayed from the earlier versions (only changed values are
         * recorded). Serialized by the AdminVersionNormalizerInterface supporting the entity, else
         * the versioned property values by property name, associations as `{id: …}`. Null in
         * collections.
         */
        public ?array $data,
    ) {
    }

    /**
     * Id of the versioned entity, as a string (`{id}` of the item IRI).
     */
    #[Ignore]
    public function getSubjectId(): string
    {
        return $this->subjectId;
    }

    /**
     * The versioned entity.
     */
    #[\Override]
    #[Ignore]
    public function getEntity(): object
    {
        return $this->subject;
    }
}
