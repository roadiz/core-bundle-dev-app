<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Setting;

use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * The values of a setting to create or update.
 *
 * The value is stored as a string, like Setting::setValue() does; a document setting value is a document id. A secret
 * setting value is write-only: callers must not show it back, and SettingManager clears it when the setting is made
 * non-secret without a new value.
 */
final class SettingInput
{
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
        public bool $visible = true,
        public FieldType $type = FieldType::STRING_T,
        public ?SettingGroup $settingGroup = null,
        public ?string $defaultValues = null,
        public mixed $value = null,
        public bool $secret = false,
    ) {
    }

    public static function fromSetting(Setting $setting): self
    {
        return new self(
            $setting->getName(),
            $setting->getDescription(),
            $setting->isVisible(),
            $setting->getType(),
            $setting->getSettingGroup(),
            $setting->getDefaultValues(),
            $setting->getValue(),
            $setting->isSecret(),
        );
    }
}
