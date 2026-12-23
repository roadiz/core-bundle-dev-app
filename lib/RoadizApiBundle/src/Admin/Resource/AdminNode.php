<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A node (`/api/admin/nodes`), whatever its status, with its node-sources (one per translation).
 * Not final: AdminNodeExport adds its children.
 *
 * @internal
 */
readonly class AdminNode implements AdminResourceInterface
{
    /**
     * @param list<AdminNodeSource>                                                                                                                                                                                                                                                      $sources
     * @param list<array{id: int, nodeName: string, nodeType: string, title: string|null, titleLocale: string|null}>|null                                                                                                                                                                $ancestors
     * @param list<array{id: int, label: string, labelLocale: string|null}>|null                                                                                                                                                                                                         $tags
     * @param list<array<string, mixed>>|null                                                                                                                                                                                                                                            $attributeValues
     * @param list<array<string, mixed>>|null                                                                                                                                                                                                                                            $realms
     * @param list<string>|null                                                                                                                                                                                                                                                          $stackTypes
     * @param array<string, 'yes'|'scheduled'|'no'|'none'>|null                                                                                                                                                                                                                          $website
     * @param array<string, string|null>|null                                                                                                                                                                                                                                            $addresses
     * @param array<string, 'complete'|'partial'|'missing'>|null                                                                                                                                                                                                                         $translationState
     * @param array{addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>, total: int, redirections: list<array{action: string, id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>}|null $addressEffects
     */
    public function __construct(
        private Node $node,
        public int $id,
        /** Unique node name, used in paths when the node-source has no URL alias. */
        public string $nodeName,
        /** Whether the node name follows the default node-source title. */
        public bool $dynamicNodeName,
        /** Node-type name, see `/api/admin/node_types/{name}`. */
        public string $nodeType,
        /** `draft`, `pending`, `published`, `archived` or `deleted`. */
        public string $status,
        /** Whether the node is shown in menus and listings. */
        public bool $visible,
        public bool $locked,
        /** Whether the node is a technical container, never reachable. */
        public bool $shadow,
        public bool $home,
        /** Whether children are hidden from the back-office tree. */
        public bool $hideChildren,
        public string $childrenOrder,
        public string $childrenOrderDirection,
        /** HTTP cache time-to-live, in minutes. */
        public int $ttl,
        /** Position among its siblings. */
        public float $position,
        /** Parent node id, null at root or when the parent is not readable (outside the chroot). */
        public ?int $parent,
        public ?\DateTime $createdAt,
        public ?\DateTime $updatedAt,
        /** Node-sources, default translation first, without `urlAliases`. */
        #[ApiProperty(readableLink: true)]
        public array $sources,
        /**
         * Item only (null in collections and exports): readable ancestors, root first, as `{id, nodeName,
         * nodeType, title, titleLocale}`, title in the `locale` query parameter (default translation otherwise). They stop
         * below the first ancestor the user may not read (above its chroot).
         */
        public ?array $ancestors = null,
        /**
         * Item, and collections with `with[]=tags` (null otherwise and in exports): tags the user may read or attach, in order, as `{id, label,
         * labelLocale}` (name in the `locale` query parameter, else in the default translation, else the tag name); set them with
         * `PUT /api/admin/nodes/{id}/tags`.
         */
        public ?array $tags = null,
        /**
         * Item only (null in collections and exports): attribute values in order, as `{id, attribute, code, type, realm,
         * values}`: attribute id and code, attribute type (AttributeInterface constant), realm id or null, and the
         * value by locale of each translation having one (dates in ISO 8601); edit them with
         * `/api/admin/nodes/{id}/attribute_values`.
         */
        public ?array $attributeValues = null,
        /**
         * Item only (null in collections and exports): realms the node joined, inherited ones included, as `{id, realm,
         * name, inheritanceType}` (`id` of the realm node, `realm` id, `root`, `none` or `auto` when inherited); edit them
         * with `/api/admin/nodes/{id}/realms`.
         */
        public ?array $realms = null,
        /** Item only (null in collections and exports): node-type names of the stack, sorted; set them with `PATCH`. */
        public ?array $stackTypes = null,
        /**
         * Whether a visitor finds the page at its address now, by locale of its node-sources: `yes`, `scheduled`, `no`,
         * or `none` without an address of its own (node-type not reachable, shadow node). Computed at read time: left out
         * of the ETag, null in exports.
         */
        public ?array $website = null,
        /**
         * Address by locale, as the public website generates it (`/en/about`, `/` for the home) whatever the status of the
         * node, null when it has none (node-type not reachable, shadow node). Null in exports. Left out of the ETag: it
         * changes with the ancestors.
         */
        public ?array $addresses = null,
        /**
         * State in every language of the site, by locale: `missing` (no node-source), `partial` (a block shown in the
         * default language is not translated) or `complete`. Computed at read time from the blocks of the page: left out
         * of the ETag, null in exports.
         */
        public ?array $translationState = null,
        /**
         * In the response of `PATCH` only, null otherwise: `addresses`, the addresses changed as `{node, nodeSource, locale, before, after}`
         * (descendants included, the first 100, `total` counts them all), and `redirections`, those `created`,
         * `retargeted` or `removed` (`action`) as `{action, id, query, type, nodeSource, previousNodeSource}`.
         */
        public ?array $addressEffects = null,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Node
    {
        return $this->node;
    }
}
