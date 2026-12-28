<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Setting;

use RZ\Roadiz\CoreBundle\Entity\SettingGroup;

/**
 * The values of a setting group to create or update.
 */
final class SettingGroupInput
{
    public function __construct(
        public string $name = '',
        public bool $inMenu = false,
    ) {
    }

    public static function fromSettingGroup(SettingGroup $settingGroup): self
    {
        return new self($settingGroup->getName(), $settingGroup->isInMenu());
    }
}
