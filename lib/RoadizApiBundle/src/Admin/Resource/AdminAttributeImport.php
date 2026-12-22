<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/attributes/import` (AttributeManager::import): the entries of `GET
 * /api/admin/attributes/export`. Its response holds the imported attributes, in the order of the entries.
 *
 * @internal
 */
final class AdminAttributeImport
{
    /**
     * @param list<mixed> $attributes
     */
    public function __construct(
        /** In the body, attributes as exported; in the response, the imported attributes as `/api/admin/attributes/{id}`. */
        #[ApiProperty(readableLink: true)]
        public array $attributes = [],
    ) {
    }

    /**
     * An attribute to create, not persisted: the subject of the CREATE vote (ROLE_ACCESS_ATTRIBUTES); the service
     * votes each imported attribute and group.
     */
    #[Ignore]
    public function getEntity(): Attribute
    {
        return new Attribute();
    }
}
