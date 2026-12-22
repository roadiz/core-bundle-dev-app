<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Repository\AdminReferenceRepository;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `attributes` usage group of a document: attributes holding it (AttributeDocuments), with
 * ROLE_ACCESS_ATTRIBUTES (empty otherwise), as `{id, label}` (attribute code) sorted by id.
 *
 * @internal
 */
final readonly class AttributeDocumentsDescriber implements AdminReferrerDescriberInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminReferenceRepository $referenceRepository,
    ) {
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return AttributeDocuments::class;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'attributes';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Attributes';
    }

    #[\Override]
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_ATTRIBUTES')) {
            return null;
        }
        $qb->innerJoin($alias.'.attribute', $alias.'_attribute');

        return $alias.'_attribute.id';
    }

    #[\Override]
    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array
    {
        return array_map(
            fn (Attribute $attribute) => ['id' => $attribute->getId(), 'label' => $attribute->getCode()],
            $this->referenceRepository->findItems($qb, $item, Attribute::class, $offset, $limit),
        );
    }
}
