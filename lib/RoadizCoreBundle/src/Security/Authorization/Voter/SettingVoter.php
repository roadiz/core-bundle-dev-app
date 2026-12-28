<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each setting and setting group action, from the ROLE_ACCESS_SETTINGS role.
 *
 * CREATE is voted on the setting or setting group to create: listing, importing or opening
 * a creation form has no subject and requires ROLE_ACCESS_SETTINGS.
 * Hidden settings (Setting::isVisible() false) follow the same rule.
 *
 * CREATE, EDIT and DELETE on a setting of SUPERADMIN_SETTINGS require ROLE_SUPERADMIN: its value grants roles.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE', Setting|SettingGroup>
 */
final class SettingVoter extends Voter
{
    public const string READ = 'READ';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    private const array ATTRIBUTES = [
        self::READ,
        self::CREATE,
        self::EDIT,
        self::DELETE,
    ];

    /**
     * Names of the settings whose value grants roles.
     */
    private const array SUPERADMIN_SETTINGS = [
        'openid_default_roles', // RZ\Roadiz\OpenId\Authentication\Provider\SettingsRoleStrategy::SETTING_NAME
    ];

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, self::ATTRIBUTES, true);
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Setting::class, true) || is_a($subjectType, SettingGroup::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && ($subject instanceof Setting || $subject instanceof SettingGroup);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_SETTINGS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_SETTINGS.');

            return false;
        }
        if (
            self::READ !== $attribute
            && $subject instanceof Setting
            && \in_array($subject->getName(), self::SUPERADMIN_SETTINGS, true)
            && !$this->accessDecisionManager->decide($token, ['ROLE_SUPERADMIN'])
        ) {
            $vote?->addReason('You must be granted with ROLE_SUPERADMIN to change a setting which grants roles.');

            return false;
        }

        return true;
    }
}
