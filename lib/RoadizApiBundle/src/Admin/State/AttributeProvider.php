<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttribute;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Repository\AttributeRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/attributes[/{id}]`: attributes; the item is null (404) unless AttributeVoter::READ is granted, and
 * holds its documents (opaque when not readable). Filters: `search`, `group`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminAttribute>
 *
 * @internal
 */
final readonly class AttributeProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AttributeRepository $attributeRepository,
        private AdminDocumentNormalizer $documentNormalizer,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminAttribute>|AdminAttribute|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminAttribute|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $attribute = null !== $id ? $this->attributeRepository->find($id) : null;

            return $attribute instanceof Attribute && $this->authorizationChecker->isGranted(AttributeVoter::READ, $attribute)
                ? AdminAttribute::fromEntity($attribute, $this->documentNormalizer)
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $attribute): AdminAttribute {
            \assert($attribute instanceof Attribute);

            return AdminAttribute::fromEntity($attribute);
        });
    }
}
