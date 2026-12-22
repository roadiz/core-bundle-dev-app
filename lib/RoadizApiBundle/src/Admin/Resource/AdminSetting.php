<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A setting (`/api/admin/settings`). The value of a secret setting is write-only: never exposed, only `hasValue`.
 *
 * @internal
 */
final readonly class AdminSetting implements AdminResourceInterface
{
    public function __construct(
        private Setting $setting,
        public int $id,
        /** Unique name: lowercase ASCII letters, any other character stored as `_`. */
        public string $name,
        public ?string $description,
        /** Whether the back-office lists it among the settings of its group. */
        public bool $visible,
        /** Whether the value is write-only: `value` is then always null. */
        public bool $secret,
        /** Value type (FieldType): 0 string, 1 date-time, 2 text, 4 markdown, 5 boolean, 6 integer, 7 decimal, 8 email, 9 documents, 11 colour, 15 enum, 18 multiple, 23 JSON, 24 CSS, 26 YAML. */
        public int $type,
        /** Setting group id, null without group. */
        public ?int $settingGroup,
        /** Comma-separated choices of an enumeration setting. */
        public ?string $defaultValues,
        /**
         * Typed value, null for a secret setting: a boolean for a boolean setting, a document id for a document
         * setting, else the stored string (a date-time as ISO 8601).
         */
        public string|int|bool|null $value,
        /** Whether a value is stored, secret or not. */
        public bool $hasValue,
    ) {
    }

    public static function fromEntity(Setting $setting): self
    {
        $raw = $setting->getRawValue();
        $hasValue = null !== $raw && '' !== $raw;

        return new self(
            $setting,
            $setting->getId() ?? throw new \LogicException('Only persisted settings are exposed.'),
            $setting->getName(),
            $setting->getDescription(),
            $setting->isVisible(),
            $setting->isSecret(),
            $setting->getType()->value,
            $setting->getSettingGroup()?->getId(),
            $setting->getDefaultValues(),
            match (true) {
                $setting->isSecret() => null,
                FieldType::BOOLEAN_T === $setting->getType() => (bool) $raw,
                FieldType::DOCUMENTS_T === $setting->getType() => $hasValue ? (int) $raw : null,
                default => $raw,
            },
            $hasValue,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Setting
    {
        return $this->setting;
    }
}
