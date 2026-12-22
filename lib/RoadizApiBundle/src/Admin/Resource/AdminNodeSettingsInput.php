<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `PATCH /api/admin/nodes/{id}` (NodeUpdater), merge-patch: an absent or `null` property is unchanged.
 * Each changed property is voted: the status right for `visible`, `hideChildren`, `locked` and `shadow`, the home
 * right for `home`, the settings right for the others (`stackTypes` included).
 *
 * @internal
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
        /**
         * Node-type names of the stack, replacing the current ones (`[]` removes them all).
         *
         * @var list<mixed>|null validated as strings: the serializer does not check collection items
         */
        #[Assert\All([new Assert\NotNull(), new Assert\Type('string')])]
        public ?array $stackTypes = null,
    ) {
    }
}
