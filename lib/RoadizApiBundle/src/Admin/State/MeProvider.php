<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Extension\AdminExtensions;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminMe;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * `GET /api/admin/me`: the current user and the personal token serving the request.
 *
 * @implements ProviderInterface<AdminMe>
 *
 * @internal
 */
final readonly class MeProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ApiTokenRepository $apiTokenRepository,
        private RoleHierarchyInterface $roleHierarchy,
        private NodeChrootResolver $nodeChrootResolver,
        private InboxManager $inboxManager,
        private AdminExtensions $adminExtensions,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminMe
    {
        $user = $this->adminAuthentication->getUser();
        $token = $this->apiTokenRepository->find($this->adminAuthentication->getApiTokenId());
        if (null === $token) {
            return null;
        }
        $chroot = $this->nodeChrootResolver->getChroot($user);
        $chrootId = $chroot?->getId();

        return new AdminMe(
            $token,
            RoadizApiBundle::API_VERSION,
            $this->adminExtensions->describe($this->adminAuthentication->getActor(), !$this->adminAuthentication->isReadOnly()),
            $user->getId() ?? throw new \LogicException('The current user is not persisted.'),
            $user->getUserIdentifier(),
            // From the security token: those of a token without administration are reduced.
            array_values($this->roleHierarchy->getReachableRoleNames($this->adminAuthentication->getRoleNames())),
            null !== $chroot && null !== $chrootId ? ['id' => $chrootId, 'nodeName' => $chroot->getNodeName()] : null,
            [
                'id' => $this->adminAuthentication->getApiTokenId(),
                'name' => $token->getName(),
                // From the security token, as ReadOnlyTokenListener enforces it.
                'readOnly' => $this->adminAuthentication->isReadOnly(),
                'administration' => $this->adminAuthentication->hasAdministration(),
                'expiresAt' => $token->getExpiresAt()->format(\DATE_ATOM),
                'sessionExpiresAt' => $token->getSessionExpiresAt()?->format(\DATE_ATOM),
            ],
            ['unread' => $this->inboxManager->countUnread($user)],
        );
    }
}
