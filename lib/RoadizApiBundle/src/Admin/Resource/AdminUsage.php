<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Where an entity is used (`/api/admin/{resource}/{id}/usage`), one group per usage contributor,
 * limited to what the user may read.
 */
final readonly class AdminUsage implements AdminResourceInterface
{
    /**
     * @param list<array{key: string, label: string, total: int|null, items: list<array<string, mixed>>, next: string|null, error?: string}> $groups
     */
    public function __construct(
        private object $subject,
        /** Id of the used entity. */
        public int|string $id,
        /**
         * Usage groups: `total` readable items, the first `items` (at most `itemsPerPage`) and
         * the `next` page of the group, if any; a group too large to compute has a null `total`
         * and an `error`.
         */
        public array $groups,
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
