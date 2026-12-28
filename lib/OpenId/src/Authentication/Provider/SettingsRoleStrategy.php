<?php

declare(strict_types=1);

namespace RZ\Roadiz\OpenId\Authentication\Provider;

use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Roles of the "openid_default_roles" setting (comma separated), given to every virtual OpenID account.
 */
class SettingsRoleStrategy implements JwtRoleStrategy
{
    public const SETTING_NAME = 'openid_default_roles';

    public function __construct(
        protected readonly ParameterBag $settingsBag,
    ) {
    }

    #[\Override]
    public function supports(): bool
    {
        return !empty($this->settingsBag->get(static::SETTING_NAME));
    }

    #[\Override]
    public function getRoles(): ?array
    {
        $settings = $this->settingsBag->get(static::SETTING_NAME);
        if (!is_string($settings)) {
            return null;
        }

        return array_values(array_filter(
            array_map(trim(...), explode(',', $settings)),
            static fn (string $role): bool => str_starts_with($role, 'ROLE_'),
        ));
    }
}
