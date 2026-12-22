<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminApiToken;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * Active personal tokens of the current user only (filtered in the query).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminApiToken>
 *
 * @internal
 */
final readonly class ApiTokenCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ApiTokenRepository $apiTokenRepository,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminApiToken>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $currentTokenId = $this->adminAuthentication->getApiTokenId();

        return $this->pagination->paginateQuery(
            $this->apiTokenRepository->createActiveByUserQueryBuilder($this->adminAuthentication->getUser()),
            fn (ApiToken $token) => AdminApiToken::fromEntity($token, $currentTokenId),
            $operation,
            $context,
        );
    }
}
