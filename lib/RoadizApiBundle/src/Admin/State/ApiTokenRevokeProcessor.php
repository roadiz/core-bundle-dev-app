<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminApiToken;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * Revokes one of the current user's personal tokens (`DELETE /api/admin/me/tokens/{id}`),
 * voted REVOKE_OWN by the operation.
 *
 * @implements ProcessorInterface<AdminApiToken, null>
 */
final readonly class ApiTokenRevokeProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $user = $this->adminAuthentication->getUser();
        if (!$data instanceof AdminApiToken || $data->getEntity()->getUser()->getId() !== $user->getId()) {
            throw new \LogicException('Only a personal token of the current user can be revoked here.');
        }

        $data->getEntity()->revoke();
        $this->entityManager->flush();

        return null;
    }
}
