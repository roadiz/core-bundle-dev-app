<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/settings/import` (SettingManager::import): the entries of `GET
 * /api/admin/settings/export`. Its response holds the imported settings, in the order of the entries.
 *
 * @internal
 */
final class AdminSettingImport
{
    /**
     * @param list<mixed> $settings
     */
    public function __construct(
        /** In the body, settings as exported; in the response, the imported settings as `/api/admin/settings/{id}`. */
        #[ApiProperty(readableLink: true)]
        public array $settings = [],
    ) {
    }

    /**
     * A setting to create, not persisted: the subject of the CREATE vote (ROLE_ACCESS_SETTINGS); the service votes
     * each imported setting and group.
     */
    #[Ignore]
    public function getEntity(): Setting
    {
        return new Setting();
    }
}
