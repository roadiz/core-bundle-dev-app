<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;

/**
 * A tag of a subtree export (`/api/admin/tags/{id}/export`): the tag item (AdminTag, with the
 * documents of its translations) and its children, down to the requested depth.
 *
 * @internal
 */
final readonly class AdminTagExport extends AdminTag
{
    /**
     * @param list<AdminTagExport>|null $children
     */
    public function __construct(
        AdminTag $tag,
        /** Children, sorted by position then id. Null when the requested depth is reached. */
        #[ApiProperty(readableLink: true)]
        public ?array $children,
    ) {
        parent::__construct(
            $tag->getEntity(),
            $tag->id,
            $tag->tagName,
            $tag->name,
            $tag->nameLocale,
            $tag->color,
            $tag->visible,
            $tag->locked,
            $tag->position,
            $tag->parent,
            $tag->childrenOrder,
            $tag->childrenOrderDirection,
            $tag->translations,
            $tag->createdAt,
            $tag->updatedAt,
        );
    }
}
