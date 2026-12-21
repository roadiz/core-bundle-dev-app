<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUser;
use RZ\Roadiz\ApiBundle\Repository\AdminUserRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/users[/{id}]`: users (UserListing); the item is null (404) unless UserVoter::VIEW is granted.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminUser>
 */
final readonly class UserProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminUserRepository $userRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminUser>|AdminUser|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminUser|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $user = null !== $id ? $this->userRepository->find($id) : null;

            return null !== $user && $this->authorizationChecker->isGranted(UserVoter::VIEW, $user) ? AdminUser::fromEntity($user) : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $user): AdminUser {
            \assert($user instanceof User);

            return AdminUser::fromEntity($user);
        });
    }
}
