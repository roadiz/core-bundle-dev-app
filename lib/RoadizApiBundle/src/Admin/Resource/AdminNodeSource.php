<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * A node-source (the content of a node in one translation) of AdminNode. Not a resource on its own.
 */
final readonly class AdminNodeSource
{
    /**
     * @param array<string, mixed>|null $fields
     */
    public function __construct(
        /** Node-source id, the `entityId` of its logs. */
        public int $id,
        /** Translation locale, see `/api/admin/translations`. */
        public string $locale,
        public ?string $title,
        public ?\DateTime $publishedAt,
        public ?\DateTime $unpublishedAt,
        /**
         * Node-type field values by field name, serialized according to the field type (fields the
         * user may not view are omitted; documents fields are not exposed yet). Relations are lists
         * of `{id, label, accessible}` (a single object or null for a many-to-one field): a node the
         * user cannot read is `{id, label: null, accessible: false}`. Null in collections: read the
         * node item.
         */
        public ?array $fields,
    ) {
    }
}
