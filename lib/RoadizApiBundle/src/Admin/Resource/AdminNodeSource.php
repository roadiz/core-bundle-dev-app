<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A node-source, the content of a node in one translation (`/api/admin/nodes/{node}/sources/{locale}`), also listed
 * in the node `sources`. Its address is in the node `addresses`. No signed URL nor other value computed at read time, so that its ETag only changes with its
 * content and relations.
 *
 * @internal
 */
final readonly class AdminNodeSource implements AdminResourceInterface
{
    /**
     * @param array<string, mixed>|null                                                                                                                                                                                                                                                  $fields
     * @param list<array{id: int, alias: string}>|null                                                                                                                                                                                                                                   $urlAliases
     * @param array{addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>, total: int, redirections: list<array{action: string, id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>}|null $addressEffects
     */
    public function __construct(
        private NodesSources $source,
        /** Node-source id, the `entityId` of its logs. */
        public int $id,
        /** Node id. */
        public int $node,
        /** Translation locale, see `/api/admin/translations`. */
        public string $locale,
        public ?string $title,
        public ?\DateTime $publishedAt,
        public ?\DateTime $unpublishedAt,
        public string $metaTitle,
        public string $metaDescription,
        public bool $noIndex,
        /**
         * Node-type field values by field name, serialized according to the field type (fields the user may not
         * view are omitted). Relations are lists of `{id, label, accessible}` (a single object or null for a
         * many-to-one field): a node the user cannot read is `{id, label: null, accessible: false}`; documents add
         * the `hotspot` and `imageCropAlignment` of the node-source. Null in collections: read the node item.
         */
        public ?array $fields,
        /** Node-source item only (null in the node `sources`): URL aliases as `{id, alias}`, by id. */
        public ?array $urlAliases = null,
        /**
         * In the response of a write only (`PATCH`, URL aliases), null otherwise: `addresses`, the addresses changed as `{node, nodeSource, locale, before, after}`
         * (descendants included, the first 100, `total` counts them all), and `redirections`, those `created`,
         * `retargeted` or `removed` (`action`) as `{action, id, query, type, nodeSource, previousNodeSource}`.
         */
        public ?array $addressEffects = null,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): NodesSources
    {
        return $this->source;
    }
}
