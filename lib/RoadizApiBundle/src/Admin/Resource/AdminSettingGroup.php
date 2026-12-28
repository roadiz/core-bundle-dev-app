<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A setting group (`/api/admin/setting_groups`); its settings are listed by `/api/admin/settings?group={id}`.
 *
 * @internal
 */
final readonly class AdminSettingGroup implements AdminResourceInterface
{
    public function __construct(
        private SettingGroup $group,
        public int $id,
        /** Unique name. */
        public string $name,
        /** Whether the back-office shows the group in its menu. */
        public bool $inMenu,
    ) {
    }

    public static function fromEntity(SettingGroup $group): self
    {
        return new self(
            $group,
            $group->getId() ?? throw new \LogicException('Only persisted setting groups are exposed.'),
            $group->getName(),
            $group->isInMenu(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): SettingGroup
    {
        return $this->group;
    }
}
