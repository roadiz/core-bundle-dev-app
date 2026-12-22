<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUserApiToken;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\AdminUserRepository;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/users/{id}/tokens[/{tokenId}]`: active personal tokens of a user (filtered in the query), 404
 * unless UserVoter::VIEW is granted on the user; the operation security then requires a superadmin.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminUserApiToken>
 *
 * @internal
 */
final readonly class UserApiTokenProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminUserRepository $userRepository,
        private ApiTokenRepository $apiTokenRepository,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminUserApiToken>|AdminUserApiToken|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminUserApiToken|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $userId = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $user = null !== $userId ? $this->userRepository->find($userId) : null;
        if (!$user instanceof User || !$this->authorizationChecker->isGranted(UserVoter::VIEW, $user)) {
            if ($operation instanceof CollectionOperationInterface) {
                throw new NotFoundHttpException('User not found.');
            }

            return null;
        }

        if ($operation instanceof CollectionOperationInterface) {
            return $this->pagination->paginateQuery(
                $this->apiTokenRepository->createActiveByUserQueryBuilder($user),
                fn (ApiToken $token) => AdminUserApiToken::fromEntity($token),
                $operation,
                $context,
            );
        }

        $tokenId = AdminQueryFilters::itemId($uriVariables['tokenId'] ?? null);
        $token = null !== $tokenId ? $this->apiTokenRepository->findOneOwnedBy($tokenId, $user) : null;

        return null !== $token && $token->isActive() ? AdminUserApiToken::fromEntity($token) : null;
    }
}
