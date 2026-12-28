<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminRealm;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RealmManagementVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/realms[/{id}]`: realms; the item is null (404) unless RealmManagementVoter::READ is granted.
 * Filters: `search`, `type`, `behaviour`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminRealm>
 *
 * @internal
 */
final readonly class RealmProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private RealmRepository $realmRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminRealm>|AdminRealm|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminRealm|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $realm = null !== $id ? $this->realmRepository->find($id) : null;

            return $realm instanceof Realm && $this->authorizationChecker->isGranted(RealmManagementVoter::READ, $realm)
                ? AdminRealm::fromEntity($realm)
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $realm): AdminRealm {
            \assert($realm instanceof Realm);

            return AdminRealm::fromEntity($realm);
        });
    }
}
