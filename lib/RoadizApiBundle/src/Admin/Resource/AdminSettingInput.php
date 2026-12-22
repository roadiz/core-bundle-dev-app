<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Setting;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/settings` (SettingManager::create, which validates the values as the back-office form).
 *
 * @internal
 */
final class AdminSettingInput
{
    public function __construct(
        /** Name, stored lowercase with any character other than an ASCII letter as `_`; unique. */
        public string $name = '',
        public ?string $description = null,
        public bool $visible = true,
        /** Whether the value is write-only. */
        public bool $secret = false,
        /** Value type (FieldType), one of the setting types. */
        public int $type = 0,
        /** Setting group id. */
        public ?int $settingGroup = null,
        /** Comma-separated choices of an enumeration setting. */
        public ?string $defaultValues = null,
        /** Value, checked against the type: a document id for a document setting. */
        public string|int|float|bool|null $value = null,
    ) {
    }

    /**
     * The setting to create, not persisted and without value: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): Setting
    {
        return (new Setting())->setName($this->name);
    }
}
