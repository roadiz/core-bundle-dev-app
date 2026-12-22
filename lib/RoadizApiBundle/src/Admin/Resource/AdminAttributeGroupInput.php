<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/attribute_groups` (AttributeManager::createGroup).
 *
 * @internal
 */
final class AdminAttributeGroupInput
{
    public function __construct(
        /** Canonical name, stored as a unique slug. */
        public string $canonicalName = '',
    ) {
    }

    /**
     * The group to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): AttributeGroup
    {
        return (new AttributeGroup())->setCanonicalName($this->canonicalName);
    }
}
