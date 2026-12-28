<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;

/**
 * What a visitor gets of a node-source now, from the node status and the publication dates of the node-source.
 *
 * The values are computed in SQL by AdminNodeRepository (filters and facets of the node listing) and here for an item:
 * both follow the same rules. A node-source never shown (expired, or unpublished before its publication date) is not
 * scheduled.
 *
 * @internal
 */
final class NodePublication
{
    public const string PUBLISHED = 'published';
    public const string SCHEDULED = 'scheduled';
    public const string UNPUBLISHED = 'unpublished';

    /** Publication of the content, whatever its node-type. */
    public const array PUBLICATIONS = [self::PUBLISHED, self::SCHEDULED, self::UNPUBLISHED];

    public const string WEBSITE_YES = 'yes';
    public const string WEBSITE_SCHEDULED = 'scheduled';
    public const string WEBSITE_NO = 'no';
    /** No address of its own: node-type not reachable, or shadow node. */
    public const string WEBSITE_NONE = 'none';

    /** Whether a visitor finds the page at its address, which also needs an available translation. */
    public const array WEBSITE = [self::WEBSITE_YES, self::WEBSITE_SCHEDULED, self::WEBSITE_NO, self::WEBSITE_NONE];

    /**
     * @return value-of<self::PUBLICATIONS>
     */
    public static function publication(NodesSources $source): string
    {
        $publishedAt = $source->getPublishedAt();
        $unpublishedAt = $source->getUnpublishedAt();

        return match (true) {
            $source->isPublished() => self::PUBLISHED,
            $source->getNode()->isPublished()
                && null !== $publishedAt
                && $publishedAt > new \DateTime()
                && (null === $unpublishedAt || $unpublishedAt > $publishedAt) => self::SCHEDULED,
            default => self::UNPUBLISHED,
        };
    }

    /**
     * @param bool $reachable whether the node-type is reachable
     *
     * @return value-of<self::WEBSITE>
     */
    public static function website(NodesSources $source, bool $reachable): string
    {
        if (!$reachable || $source->getNode()->isShadow()) {
            return self::WEBSITE_NONE;
        }
        if (!$source->getTranslation()->isAvailable()) {
            return self::WEBSITE_NO;
        }

        return match (self::publication($source)) {
            self::PUBLISHED => self::WEBSITE_YES,
            self::SCHEDULED => self::WEBSITE_SCHEDULED,
            self::UNPUBLISHED => self::WEBSITE_NO,
        };
    }
}
