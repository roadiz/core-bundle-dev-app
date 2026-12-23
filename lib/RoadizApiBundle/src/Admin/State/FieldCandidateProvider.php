<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Order;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\MappingException as ORMMappingException;
use Doctrine\Persistence\Mapping\MappingException;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFieldCandidate;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemInterface;
use RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/node_types/{name}/fields/{field}/candidates?search=`: values a relation field
 * accepts, with the rules of the back-office explorers:
 *
 * - `nodes`: nodes of the allowed node-types, inside the actor's chroot or published (deleted
 *   nodes excepted), searched in titles and node names;
 * - `custom-forms`: custom forms (the field needs ROLE_ACCESS_CUSTOMFORMS to be viewed);
 * - `many-to-many`, `many-to-one`: entities of the configured `classname`, `where` criteria
 *   applied (on columns or single-valued associations; a criterion that cannot be applied is a
 *   404), searched in the `searchable` fields, labelled by `displayable`; joins to nodes are
 *   refused (they would bypass the node rules);
 * - `single-provider`, `multiple-provider`: items of the configured explorer provider, which may
 *   require a role (RoleAwareExplorerProviderInterface, 403); nodes it lists are filtered as node
 *   candidates.
 *
 * Other fields, documents fields (not exposed yet) and fields the user may not view
 * (NodeTypeFieldVoter::VIEW) are a 404.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminFieldCandidate>
 *
 * @internal
 */
final readonly class FieldCandidateProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private DecoratedNodeTypes $nodeTypes,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminNodeRepository $nodeRepository,
        private AdminNodeNormalizer $normalizer,
        private EntityManagerInterface $entityManager,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminFieldCandidate>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $user = $this->adminAuthentication->getUser();
        $field = $this->getField($uriVariables['name'] ?? null, $uriVariables['field'] ?? null)
            ?? throw new NotFoundHttpException('This field has no candidates.');
        $search = $context['filters']['search'] ?? null;
        if (null !== $search && !\is_string($search)) {
            throw new BadRequestHttpException('"search" must be a string.');
        }
        $search = '' !== trim($search ?? '') ? trim((string) $search) : null;

        if (FieldType::NODES_T === $field->getType()) {
            $chroot = $this->chrootResolver->getChroot($user);
            $nodeTypes = array_values(array_filter(
                array_map(fn (mixed $value) => trim(\is_scalar($value) ? (string) $value : ''), $field->getDefaultValuesAsArray()),
                fn (string $value) => '' !== $value,
            ));

            return $this->pagination->paginateQuery(
                $this->nodeRepository->createAdminListQueryBuilder(
                    null !== $chroot ? $this->offspringResolver->getAllOffspringIds($chroot) : null,
                    true,
                    array_filter(['search' => $search, 'nodeTypes' => [] !== $nodeTypes ? $nodeTypes : null]),
                ),
                fn (Node $node) => new AdminFieldCandidate($node, (int) $node->getId(), $this->normalizer->nodeLabel($node), $this->normalizer->nodeLabelLocale($node)),
                $operation,
                $context,
            );
        }

        return match ($field->getType()) {
            FieldType::CUSTOM_FORMS_T => $this->paginateEntities(CustomForm::class, [], ['name', 'displayName'], ['displayName' => 'ASC'], 'getDisplayName', $search, $operation, $context),
            FieldType::MANY_TO_MANY_T, FieldType::MANY_TO_ONE_T => $this->paginateJoin($field, $search, $operation, $context),
            FieldType::SINGLE_PROVIDER_T, FieldType::MULTI_PROVIDER_T => $this->paginateProvider($field, $search, $operation, $context),
            default => throw new NotFoundHttpException('This field has no candidates.'),
        };
    }

    private function getField(mixed $nodeTypeName, mixed $fieldName): ?NodeTypeField
    {
        $nodeType = \is_string($nodeTypeName) ? $this->nodeTypes->get($nodeTypeName) : null;
        // The bag is also keyed by node-source class names.
        if (!$nodeType instanceof NodeType || $nodeType->getName() !== $nodeTypeName || !\is_string($fieldName)) {
            return null;
        }
        $field = $nodeType->getFieldByName($fieldName);

        return $field instanceof NodeTypeField && $this->authorizationChecker->isGranted(NodeTypeFieldVoter::VIEW, $field) ? $field : null;
    }

    /**
     * @return TraversablePaginator<AdminFieldCandidate>
     */
    private function paginateJoin(NodeTypeField $field, ?string $search, Operation $operation, array $context): TraversablePaginator
    {
        $configuration = $field->getDefaultValuesAsArray();
        $class = $this->entityClass(ltrim(\is_string($configuration['classname'] ?? null) ? $configuration['classname'] : '', '\\'));
        if (
            null === $class
            || is_a($class, Node::class, true)
            || is_a($class, NodesSources::class, true)
        ) {
            throw new NotFoundHttpException('This field has no candidates.');
        }

        $where = [];
        foreach (\is_array($configuration['where'] ?? null) ? $configuration['where'] : [] as $criterion) {
            if (\is_array($criterion) && \is_string($criterion['field'] ?? null)) {
                $where[$criterion['field']] = $criterion['value'] ?? null;
            }
        }
        $orderBy = [];
        foreach (\is_array($configuration['orderBy'] ?? null) ? $configuration['orderBy'] : [] as $order) {
            if (\is_array($order) && \is_string($order['field'] ?? null)) {
                $orderBy[$order['field']] = 'DESC' === strtoupper(\is_string($order['direction'] ?? null) ? $order['direction'] : '') ? 'DESC' : 'ASC';
            }
        }
        $searchable = array_values(array_filter(\is_array($configuration['searchable'] ?? null) ? $configuration['searchable'] : [], is_string(...)));
        $displayable = \is_string($configuration['displayable'] ?? null) ? $configuration['displayable'] : '';

        return $this->paginateEntities($class, $where, $searchable, $orderBy, $displayable, $search, $operation, $context);
    }

    /**
     * Entity class of a field `classname`, an interface or an abstract class mapped by
     * `resolve_target_entities` resolving to its entity; null when it is not an entity.
     *
     * @return class-string|null
     */
    private function entityClass(string $class): ?string
    {
        if (!class_exists($class) && !interface_exists($class)) {
            return null;
        }
        try {
            // ResolveTargetEntityListener answers the metadata of the target entity.
            return $this->entityManager->getClassMetadata($class)->getName();
        } catch (MappingException|ORMMappingException) {
            return null;
        }
    }

    /**
     * Entities matching the configured criteria, searched in their searchable fields only (never
     * in every text column), sorted with the identifier as tiebreaker.
     *
     * @param class-string                $class
     * @param array<string, mixed>        $where
     * @param list<string>                $searchable
     * @param array<string, 'ASC'|'DESC'> $orderBy
     *
     * @return TraversablePaginator<AdminFieldCandidate>
     */
    private function paginateEntities(string $class, array $where, array $searchable, array $orderBy, string $displayable, ?string $search, Operation $operation, array $context): TraversablePaginator
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $repository = $this->entityManager->getRepository($class);
        if (!method_exists($class, $displayable)) {
            throw new NotFoundHttpException('This field has no candidates.');
        }

        // Columns and single-valued associations (compared by identifier), as the back-office explorer.
        $comparable = fn (string $fieldName): bool => $metadata->hasField($fieldName)
            || ($metadata->hasAssociation($fieldName) && $metadata->isSingleValuedAssociation($fieldName));
        $criteria = Criteria::create();
        foreach ($where as $fieldName => $value) {
            // A criterion that cannot be applied would list entities outside the configured scope.
            if (!$comparable($fieldName)) {
                throw new NotFoundHttpException('This field has no candidates.');
            }
            if ($metadata->hasAssociation($fieldName) && null !== $value) {
                // Associations are matched by object: the configured value is the target id.
                if (!\is_scalar($value)) {
                    throw new NotFoundHttpException('This field has no candidates.');
                }
                $value = $this->entityManager->getReference($metadata->getAssociationTargetClass($fieldName), $value);
            }
            $criteria->andWhere(Criteria::expr()->eq($fieldName, $value));
        }
        $searchable = array_values(array_filter($searchable, $metadata->hasField(...)));
        if (null !== $search && [] !== $searchable) {
            $criteria->andWhere(Criteria::expr()->orX(...array_map(fn (string $fieldName) => Criteria::expr()->contains($fieldName, $search), $searchable)));
        }
        $orderBy = array_filter($orderBy, $comparable, \ARRAY_FILTER_USE_KEY);
        foreach ($metadata->getIdentifierFieldNames() as $identifier) {
            $orderBy[$identifier] ??= 'ASC';
        }
        $criteria->orderBy(array_map(Order::from(...), $orderBy));

        return $this->pagination->paginate(function (int $offset, int $limit) use ($repository, $criteria, $displayable): array {
            $total = $repository->matching($criteria)->count();
            $page = $repository->matching((clone $criteria)->setFirstResult($offset)->setMaxResults($limit))->toArray();

            return [array_values(array_map(function (mixed $entity) use ($displayable): AdminFieldCandidate {
                \assert(\is_object($entity));
                $label = $entity->$displayable();

                return new AdminFieldCandidate(
                    $entity,
                    AdminNodeNormalizer::id(method_exists($entity, 'getId') ? $entity->getId() : null) ?? '',
                    \is_scalar($label) || $label instanceof \Stringable ? (string) $label : '',
                );
            }, $page)), $total];
        }, $operation, $context);
    }

    /**
     * @return TraversablePaginator<AdminFieldCandidate>
     */
    private function paginateProvider(NodeTypeField $field, ?string $search, Operation $operation, array $context): TraversablePaginator
    {
        $provider = $this->normalizer->getProvider($field) ?? throw new NotFoundHttpException('This field has no candidates.');
        if ($provider instanceof RoleAwareExplorerProviderInterface && !$this->authorizationChecker->isGranted($provider->getRequiredRole())) {
            throw new AccessDeniedHttpException('Access denied to the candidates of this field.');
        }
        $options = [];
        $configuredOptions = $field->getDefaultValuesAsArray()['options'] ?? [];
        foreach (\is_array($configuredOptions) ? $configuredOptions : [] as $option) {
            if (\is_array($option) && \is_string($option['name'] ?? null)) {
                $options[$option['name']] = $option['value'] ?? null;
            }
        }

        return $this->pagination->paginate(function (int $offset, int $limit) use ($provider, $options, $search): array {
            // itemsPerPage=0 only asks for the total.
            $options = [...$options, 'search' => $search, 'page' => intdiv($offset, max(1, $limit)) + 1, 'itemPerPage' => max(1, $limit)];
            $candidates = [];
            foreach (0 === $limit ? [] : $provider->getItems($options) as $item) {
                if (!$item instanceof ExplorerItemInterface) {
                    continue;
                }
                $reference = $this->normalizer->explorerItemReference($item);
                // Nodes the user may neither read nor pick are left out.
                if ($reference['accessible'] && null !== $reference['id']) {
                    $original = $item->getOriginal();
                    $candidates[] = new AdminFieldCandidate(\is_object($original) ? $original : $item, $reference['id'], (string) $reference['label'], $reference['labelLocale']);
                }
            }
            $itemCount = $provider->getFilters($options)['itemCount'] ?? null;

            // ponytail: the provider's total may count nodes left out of the page; filtering
            // in the provider query needs a node-aware provider API.
            return [$candidates, is_numeric($itemCount) ? (int) $itemCount : \count($candidates)];
        }, $operation, $context);
    }
}
