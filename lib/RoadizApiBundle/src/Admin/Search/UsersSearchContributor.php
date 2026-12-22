<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Repository\AdminUserRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `users` search group: users whose username, email, public, first or last name contains the
 * searched text, as `{id, username, publicName}`, most recently updated first. Filtered in the
 * query as UserVoter::VIEW: ROLE_ACCESS_USERS required, super admins listed to super admins only,
 * and a chrooted actor only lists users chrooted inside its own chroot.
 *
 * @internal
 */
final readonly class UsersSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminUserRepository $userRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'users';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Users';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_USERS')) {
            return [[], 0];
        }

        $superAdmin = $this->authorizationChecker->isGranted('ROLE_SUPERADMIN');
        // ponytail: the user chroot column stands for the chroot resolver of the subject (UserVoter);
        // a project resolving Roadiz users' chroots elsewhere needs its own contributor.
        $chroot = $superAdmin ? null : $this->chrootResolver->getChroot($this->adminAuthentication->getUser());
        $scope = null !== $chroot ? array_values($this->offspringResolver->getAllOffspringIds($chroot)) : null;

        [$users, $total] = $this->userRepository->search($query->search, $superAdmin, $scope, $offset, $limit);

        return [array_map(fn (User $user) => [
            'id' => $user->getId(),
            'username' => $user->getUsername(),
            'publicName' => $user->getPublicName(),
        ], $users), $total];
    }
}
