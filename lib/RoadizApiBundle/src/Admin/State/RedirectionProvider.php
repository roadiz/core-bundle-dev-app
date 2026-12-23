<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminRedirection;
use RZ\Roadiz\ApiBundle\Repository\AdminRedirectionRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RedirectionVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/redirections[/{id}]`: redirections; the item is null (404) unless RedirectionVoter::READ is granted.
 * The target node-source is only described when its node is readable (NodeVoter::READ). Filters: `search`, `node`,
 * `locale`, `type`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminRedirection>
 *
 * @internal
 */
final readonly class RedirectionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminRedirectionRepository $redirectionRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminRedirection>|AdminRedirection|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminRedirection|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $redirection = null !== $id ? $this->redirectionRepository->find($id) : null;

            return null !== $redirection && $this->authorizationChecker->isGranted(RedirectionVoter::READ, $redirection) ? $this->toResource($redirection) : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $redirection): AdminRedirection {
            \assert($redirection instanceof Redirection);

            return $this->toResource($redirection);
        });
    }

    public function toResource(Redirection $redirection): AdminRedirection
    {
        $target = $redirection->getRedirectNodeSource();

        return AdminRedirection::fromEntity($redirection, null !== $target && $this->authorizationChecker->isGranted(NodeVoter::READ, $target));
    }
}
