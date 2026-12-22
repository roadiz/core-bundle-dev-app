<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Acting on another user requires holding every role of that user and a node scope at least as wide
 * as its own: its chroot is the actor's chroot or one of its descendants. Only a superadmin acts on
 * a superadmin, changes a chroot, or changes the security, roles or groups of its own account.
 * CREATE, voted on the user to create (not persisted), only needs ROLE_ACCESS_USERS: the groups
 * given at creation are voted GroupVoter::ASSIGN by UserManager.
 * IMPERSONATE only compares the roles and scopes: the role allowing to impersonate is the one of the `switch_user`
 * option of the firewall, checked by Symfony before ImpersonationListener votes this attribute.
 */
final class UserVoter extends Voter
{
    public const string VIEW = 'USER_VIEW';
    public const string CREATE = 'USER_CREATE';
    public const string EDIT = 'USER_EDIT';
    public const string EDIT_DETAIL = 'USER_EDIT_DETAIL';
    public const string EDIT_ROLES = 'USER_EDIT_ROLES';
    public const string EDIT_GROUPS = 'USER_EDIT_GROUPS';
    public const string EDIT_CHROOT = 'USER_EDIT_CHROOT';
    public const string EDIT_SECURITY = 'USER_EDIT_SECURITY';
    public const string DELETE = 'USER_DELETE';
    public const string VIEW_HISTORY = 'USER_VIEW_HISTORY';
    public const string IMPERSONATE = 'USER_IMPERSONATE';

    private const array ATTRIBUTES = [
        self::VIEW,
        self::CREATE,
        self::EDIT,
        self::EDIT_DETAIL,
        self::EDIT_ROLES,
        self::EDIT_GROUPS,
        self::EDIT_CHROOT,
        self::EDIT_SECURITY,
        self::DELETE,
        self::VIEW_HISTORY,
        self::IMPERSONATE,
    ];

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly NodeChrootResolver $chrootResolver,
        private readonly NodeOffspringResolverInterface $nodeOffspringResolver,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, self::ATTRIBUTES, true) && $subject instanceof UserInterface;
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, self::ATTRIBUTES, true);
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, UserInterface::class, true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        // Until 2.7, these actions voted USER_EDIT: every voter deciding it, the project ones included, still does.
        // Managers of groups only (ROLE_ACCESS_GROUPS) never needed it to change group members.
        if (
            (\in_array($attribute, [self::EDIT_ROLES, self::EDIT_CHROOT, self::EDIT_SECURITY, self::DELETE], true)
                || (self::EDIT_GROUPS === $attribute && $this->granted($token, 'ROLE_ACCESS_USERS')))
            && !$this->accessDecisionManager->decide($token, [self::EDIT], $subject)
        ) {
            $vote?->addReason(sprintf('%s is not granted on the user.', self::EDIT));

            return false;
        }

        if ($this->granted($token, 'ROLE_SUPERADMIN')) {
            $vote?->addReason('Token is granted with ROLE_SUPERADMIN.');

            return true;
        }

        // if the subject is not a User instance, do not grant access
        if (!$subject instanceof UserInterface) {
            $vote?->addReason('Subject is not a User instance.');

            return false;
        }

        // The user to create has no identity nor roles yet.
        if (self::CREATE === $attribute) {
            return $this->granted($token, 'ROLE_ACCESS_USERS');
        }

        $isOwnUser = $subject->getUserIdentifier() === $token->getUser()?->getUserIdentifier();

        // If subject User is a super admin, deny access to all actions unless the user is also a super admin.
        // A super admin acting with reduced roles (an API token without administration) keeps its own account,
        // whose security, roles, groups and chroot stay refused below.
        if (!$isOwnUser && \in_array('ROLE_SUPERADMIN', $subject->getRoles(), true)) {
            $vote?->addReason('Subject is a super admin, access denied unless you are also a super admin.');

            return false;
        }

        if ($isOwnUser) {
            $vote?->addReason('User is acting on its own account.');
        }

        return match ($attribute) {
            self::VIEW => $isOwnUser || ($this->granted($token, 'ROLE_ACCESS_USERS') && $this->isInsideScope($subject, $token, $vote)),
            self::EDIT => $isOwnUser || $this->canManage($subject, $token, $vote),
            self::EDIT_DETAIL => $this->canEditDetail($isOwnUser, $subject, $token, $vote),
            self::EDIT_ROLES, self::EDIT_SECURITY => !$this->isOwnAccountChange($isOwnUser, $vote)
                && $this->canManage($subject, $token, $vote),
            // Group members are managed from the user pages or from the group pages.
            self::EDIT_GROUPS => !$this->isOwnAccountChange($isOwnUser, $vote)
                && ($this->granted($token, 'ROLE_ACCESS_USERS') || $this->granted($token, 'ROLE_ACCESS_GROUPS'))
                && $this->isWithinReach($subject, $token, $vote),
            self::DELETE => $this->granted($token, 'ROLE_ACCESS_USERS_DELETE')
                && ($isOwnUser || $this->canManage($subject, $token, $vote)),
            self::IMPERSONATE => $this->isWithinReach($subject, $token, $vote),
            self::VIEW_HISTORY => $this->canViewHistory($isOwnUser, $token, $vote),
            // EDIT_CHROOT: only superadmins change a chroot.
            default => false,
        };
    }

    private function granted(TokenInterface $token, string $role): bool
    {
        return $this->accessDecisionManager->decide($token, [$role]);
    }

    private function isOwnAccountChange(bool $isOwnUser, ?Vote $vote): bool
    {
        if ($isOwnUser) {
            $vote?->addReason('Only a super admin changes the security, roles, groups or chroot of its own account.');
        }

        return $isOwnUser;
    }

    private function canManage(UserInterface $subject, TokenInterface $token, ?Vote $vote): bool
    {
        return $this->granted($token, 'ROLE_ACCESS_USERS') && $this->isWithinReach($subject, $token, $vote);
    }

    /**
     * The subject holds no role the actor lacks and is inside the actor's node scope.
     */
    private function isWithinReach(UserInterface $subject, TokenInterface $token, ?Vote $vote): bool
    {
        foreach ($subject->getRoles() as $role) {
            if (!$this->granted($token, $role)) {
                $vote?->addReason(sprintf('Subject user has %s, which is not granted to you.', $role));

                return false;
            }
        }

        return $this->isInsideScope($subject, $token, $vote);
    }

    private function isInsideScope(UserInterface $subject, TokenInterface $token, ?Vote $vote): bool
    {
        $chroot = $this->chrootResolver->getChroot($token->getUser());
        if (null === $chroot) {
            return true;
        }

        $subjectChroot = $this->chrootResolver->getChroot($subject);
        if (
            null === $subjectChroot
            || ($subjectChroot->getId() !== $chroot->getId()
                && !\in_array($subjectChroot->getId(), $this->nodeOffspringResolver->getAllOffspringIds($chroot), true))
        ) {
            $vote?->addReason('Subject user is not chrooted inside your own chroot.');

            return false;
        }

        return true;
    }

    private function canEditDetail(bool $isOwnUser, UserInterface $subject, TokenInterface $token, ?Vote $vote): bool
    {
        if (!$this->granted($token, 'ROLE_ACCESS_USERS_DETAIL')) {
            $vote?->addReason('Users must have ROLE_ACCESS_USERS_DETAIL to edit details, even if it is their own account.');

            return false;
        }

        return $isOwnUser || $this->canManage($subject, $token, $vote);
    }

    private function canViewHistory(bool $isOwnUser, TokenInterface $token, ?Vote $vote): bool
    {
        if ($isOwnUser) {
            $vote?->addReason('Users can see their own history.');

            return true;
        }

        return $this->granted($token, 'ROLE_ACCESS_LOGS') && $this->granted($token, 'ROLE_ACCESS_USERS');
    }
}
