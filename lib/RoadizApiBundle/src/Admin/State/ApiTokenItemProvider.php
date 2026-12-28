<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * An active personal token of the current user, or null (404): another user's token is not
 * revealed.
 *
 * @implements ProviderInterface<AdminApiToken>
 *
 * @internal
 */
final readonly class ApiTokenItemProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ApiTokenRepository $apiTokenRepository,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminApiToken
    {
        $user = $this->adminAuthentication->getUser();
        $id = $uriVariables['id'] ?? null;
        if (!is_numeric($id)) {
            return null;
        }

        $token = $this->apiTokenRepository->findOneActiveOwnedBy((int) $id, $user);

        return null !== $token ? AdminApiToken::fromEntity($token, $this->adminAuthentication->isCurrentSession($token)) : null;
    }
}
