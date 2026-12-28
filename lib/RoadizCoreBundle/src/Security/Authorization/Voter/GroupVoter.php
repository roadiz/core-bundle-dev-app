<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Giving a group, changing its roles, its members or deleting it requires holding every role the group
 * reaches (being a member is not enough). Changing its roles or deleting it also requires the right to
 * change the groups of each of its other members (UserVoter::EDIT_GROUPS). Reading a group and creating one only
 * require ROLE_ACCESS_GROUPS, as the back-office list and creation form.
 *
 * Voting with a Group object as attribute (`is_granted(group)`) is deprecated: use GROUP_EDIT or GROUP_ASSIGN.
 */
class GroupVoter extends Voter
{
    /**
     * Read the group, its roles and its member count, as the back-office list.
     */
    public const string READ = 'GROUP_READ';
    /**
     * Create the group (the subject is a group not persisted yet).
     */
    public const string CREATE = 'GROUP_CREATE';
    public const string EDIT = 'GROUP_EDIT';
    public const string EDIT_ROLES = 'GROUP_EDIT_ROLES';
    public const string EDIT_USERS = 'GROUP_EDIT_USERS';
    public const string DELETE = 'GROUP_DELETE';
    /**
     * Give the group to a user, or take it away, from the user pages: no group management role required.
     */
    public const string ASSIGN = 'GROUP_ASSIGN';

    private const array ATTRIBUTES = [self::READ, self::CREATE, self::EDIT, self::EDIT_ROLES, self::EDIT_USERS, self::DELETE, self::ASSIGN];

    /**
     * @param string                              $prefix                unused, kept for backward compatibility
     * @param AccessDecisionManagerInterface|null $accessDecisionManager without it, GROUP_EDIT_ROLES and GROUP_DELETE are denied
     * @param GroupRepository|null                $groupRepository       members as stored; without it, Group::$users is read
     */
    public function __construct(// @phpstan-ignore constructor.unusedParameter
        private readonly RoleHierarchyInterface $roleHierarchy,
        string $prefix = 'ROLE_',
        private readonly ?AccessDecisionManagerInterface $accessDecisionManager = null,
        private readonly ?GroupRepository $groupRepository = null,
    ) {
    }

    #[\Override]
    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        foreach ($attributes as $attribute) {
            if ($attribute instanceof Group) {
                trigger_deprecation('roadiz/core-bundle', '2.7.61', 'Voting with a Group object as attribute is deprecated, vote "%s" or "%s" with the group as subject instead.', self::EDIT, self::ASSIGN);

                return $this->isLegacyGranted($attribute, $token, $vote) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
            }
        }

        return parent::vote($token, $subject, $attributes, $vote);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, self::ATTRIBUTES, true) && $subject instanceof Group;
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, self::ATTRIBUTES, true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$subject instanceof Group) {
            return false;
        }
        $roles = $this->extractRoles($token);
        if (\in_array('ROLE_SUPERADMIN', $roles, true)) {
            $vote?->addReason('Token is granted with ROLE_SUPERADMIN.');

            return true;
        }
        if (self::ASSIGN === $attribute) {
            return $this->holdsGroupRoles($subject, $roles, $vote);
        }
        if (!$this->isRoleContained('ROLE_ACCESS_GROUPS', $roles)) {
            $vote?->addReason('Managing groups requires ROLE_ACCESS_GROUPS.');

            return false;
        }

        return match ($attribute) {
            self::READ, self::CREATE => true,
            self::EDIT => $this->isLegacyGranted($subject, $token, $vote),
            self::EDIT_USERS => $this->holdsGroupRoles($subject, $roles, $vote),
            default => $this->holdsGroupRoles($subject, $roles, $vote) && $this->canEditMembersGroups($subject, $token, $vote),
        };
    }

    /**
     * Superadmins, members of the group and users holding every role it reaches.
     */
    private function isLegacyGranted(Group $group, TokenInterface $token, ?Vote $vote): bool
    {
        $roles = $this->extractRoles($token);
        if (\in_array('ROLE_SUPERADMIN', $roles, true)) {
            return true;
        }
        $user = $token->getUser();
        if (
            $user instanceof User
            && $user->getGroups()->exists(fn ($key, Group $userGroup) => $group->getId() === $userGroup->getId())
        ) {
            return true;
        }

        return $this->holdsGroupRoles($group, $roles, $vote);
    }

    /**
     * @param string[] $roles the token reachable roles
     */
    private function holdsGroupRoles(Group $group, array $roles, ?Vote $vote): bool
    {
        foreach ($this->extractGroupRoles($group) as $role) {
            if (!$this->isRoleContained($role, $roles)) {
                $vote?->addReason(sprintf('User does not have the role "%s" required by group "%s".', $role, $group->getName()));

                return false;
            }
        }

        return true;
    }

    private function canEditMembersGroups(Group $group, TokenInterface $token, ?Vote $vote): bool
    {
        if (null === $this->accessDecisionManager) {
            $vote?->addReason('No access decision manager to check the group members.');

            return false;
        }
        $identifier = $token->getUser()?->getUserIdentifier();
        // Group::$users is the inverse side: not updated when a user gains or loses the group.
        $members = null !== $this->groupRepository && null !== $group->getId()
            ? $this->groupRepository->findMembers($group)
            : $group->getUsers();
        foreach ($members as $member) {
            if ($member->getUserIdentifier() === $identifier) {
                continue;
            }
            if (!$this->accessDecisionManager->decide($token, [UserVoter::EDIT_GROUPS], $member)) {
                $vote?->addReason(sprintf('You cannot change the groups of member "%s".', $member->getUserIdentifier()));

                return false;
            }
        }

        return true;
    }

    /**
     * @return string[]
     */
    protected function extractRoles(TokenInterface $token): array
    {
        return $this->roleHierarchy->getReachableRoleNames($token->getRoleNames());
    }

    /**
     * @return string[]
     */
    protected function extractGroupRoles(Group $group): array
    {
        return $this->roleHierarchy->getReachableRoleNames($group->getRoles());
    }

    /**
     * @param string[] $roles
     */
    protected function isRoleContained(string $role, array $roles): bool
    {
        return \in_array($role, $roles, true);
    }
}
