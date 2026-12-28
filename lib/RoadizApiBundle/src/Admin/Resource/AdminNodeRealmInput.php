<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/nodes/{id}/realms` (NodeRealmManager::join()).
 *
 * @internal
 */
final readonly class AdminNodeRealmInput
{
    public function __construct(
        /** Realm id. */
        #[Assert\Positive]
        public int $realm,
        /** `root` (default: the descendants inherit the realm) or `none` (the node alone). */
        public string $inheritanceType = RealmInterface::INHERITANCE_ROOT,
    ) {
    }
}
