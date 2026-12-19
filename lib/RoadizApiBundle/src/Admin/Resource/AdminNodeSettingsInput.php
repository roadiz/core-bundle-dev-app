<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Body of `PATCH /api/admin/nodes/{id}` (NodeUpdater), merge-patch: an absent or `null` property is unchanged.
 * Each changed property is voted: the status right for `visible`, `hideChildren`, `locked` and `shadow`, the home
 * right for `home`, the settings right for the others.
 */
final readonly class AdminNodeSettingsInput
{
    public function __construct(
        /** Slugified before it is saved; unique among nodes. */
        public ?string $nodeName = null,
        /** Whether the node name follows the default node-source title. */
        public ?bool $dynamicNodeName = null,
        public ?bool $visible = null,
        public ?bool $hideChildren = null,
        public ?bool $locked = null,
        public ?bool $shadow = null,
        public ?bool $home = null,
        /** `position`, `nodeName`, `createdAt`, `updatedAt` or `ns.publishedAt`. */
        public ?string $childrenOrder = null,
        /** `ASC` or `DESC`. */
        public ?string $childrenOrderDirection = null,
        /** HTTP cache time-to-live, in minutes (0 or more). */
        public ?int $ttl = null,
    ) {
    }
}
