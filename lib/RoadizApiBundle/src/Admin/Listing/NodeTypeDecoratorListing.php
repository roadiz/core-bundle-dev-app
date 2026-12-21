<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeTypeDecoratorRepository;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Node-type decorators (ROLE_ACCESS_NODETYPES, as NodeTypeDecoratorVoter::READ of Core: no per-item restriction),
 * sorted by id. Served by `GET /api/admin/node_type_decorators`.
 *
 * @experimental the contract may still change
 */
final readonly class NodeTypeDecoratorListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminNodeTypeDecoratorRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return NodeTypeDecorator::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Node-type decorators';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Node-type decorators, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('nodeType', 'string', 'Node-type name: the decorators of the node-type and of its fields.'),
            new AdminListingFilter('property', 'enum', 'Decorated property.', values: array_column(NodeTypeDecoratorProperty::cases(), 'value')),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminNodeTypeDecoratorRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_NODETYPES');
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return AdminListingQuery::count($this->createQueryBuilder($filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return AdminListingQuery::page($this->createQueryBuilder($filters), $offset, $limit);
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof NodeTypeDecorator);

        return ['id' => (int) $item->getId(), 'label' => \sprintf('%s (%s)', $item->getPath(), $item->getProperty()->value)];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createQueryBuilder(array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $nodeType = AdminQueryFilters::string($query, 'nodeType')) {
            $filters['nodeType'] = $nodeType;
        }
        if (null !== $property = AdminQueryFilters::string($query, 'property')) {
            $filters['property'] = NodeTypeDecoratorProperty::tryFrom($property)
                ?? throw new BadRequestHttpException('"property" must be a node-type decorator property.');
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminNodeTypeDecoratorRepository::ORDER_FIELDS, 'Node-type decorators'));
    }
}
