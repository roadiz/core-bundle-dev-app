<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/setting_groups` (SettingManager::createGroup).
 *
 * @internal
 */
final class AdminSettingGroupInput
{
    public function __construct(
        /** Unique name. */
        public string $name = '',
        public bool $inMenu = false,
    ) {
    }

    /**
     * The group to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): SettingGroup
    {
        return (new SettingGroup())->setName($this->name);
    }
}
