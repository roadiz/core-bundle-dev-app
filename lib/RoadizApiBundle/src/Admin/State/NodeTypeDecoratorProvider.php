<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeDecorator;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeTypeDecoratorRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeDecoratorVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/node_type_decorators[/{id}]`: node-type decorators; the item is null (404) unless
 * NodeTypeDecoratorVoter::READ is granted. Filters: `nodeType`, `property`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminNodeTypeDecorator>
 *
 * @internal
 */
final readonly class NodeTypeDecoratorProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminNodeTypeDecoratorRepository $repository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNodeTypeDecorator>|AdminNodeTypeDecorator|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminNodeTypeDecorator|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $decorator = null !== $id ? $this->repository->find($id) : null;

            return $decorator instanceof NodeTypeDecorator && $this->authorizationChecker->isGranted(NodeTypeDecoratorVoter::READ, $decorator)
                ? AdminNodeTypeDecorator::fromEntity($decorator)
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $decorator): AdminNodeTypeDecorator {
            \assert($decorator instanceof NodeTypeDecorator);

            return AdminNodeTypeDecorator::fromEntity($decorator);
        });
    }
}
