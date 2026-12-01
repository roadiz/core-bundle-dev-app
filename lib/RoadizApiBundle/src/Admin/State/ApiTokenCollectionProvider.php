<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminApiToken;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * Active personal tokens of the current user only (filtered in the query).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminApiToken>
 */
final readonly class ApiTokenCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ApiTokenRepository $apiTokenRepository,
    ) {
    }

    /**
     * @return list<AdminApiToken>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $user = $this->adminAuthentication->getUser();
        $currentTokenId = $this->adminAuthentication->getApiTokenId();

        return array_map(
            fn (ApiToken $token) => AdminApiToken::fromEntity($token, $currentTokenId),
            $this->apiTokenRepository->findActiveByUser($user),
        );
    }
}
