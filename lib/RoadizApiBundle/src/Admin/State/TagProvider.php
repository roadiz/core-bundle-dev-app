<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/tags[/{id}]`: tags; the item is null (404) unless TagVoter::READ is granted,
 * and holds the documents of its translations (opaque when not readable). Filters: `search`
 * (tag names and translated names), `parent`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminTag>
 */
final readonly class TagProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminTagRepository $tagRepository,
        private AdminDocumentNormalizer $documentNormalizer,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminTag>|AdminTag|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminTag|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $tag = null !== $id ? $this->tagRepository->find($id) : null;

            return null !== $tag && $this->authorizationChecker->isGranted(TagVoter::READ, $tag) ? $this->toResource($tag, true) : null;
        }

        $query = $context['filters'] ?? [];
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }
        if (null !== $parent = AdminQueryFilters::string($query, 'parent')) {
            $filters['parent'] = AdminQueryFilters::id($parent);
        }

        return $this->pagination->paginateQuery(
            $this->tagRepository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminTagRepository::ORDER_FIELDS, 'Tags')),
            fn (Tag $tag) => $this->toResource($tag, false),
            $operation,
            $context,
        );
    }

    /**
     * @param bool $withDocuments whether translation documents are read (item only: votes cost queries)
     */
    private function toResource(Tag $tag, bool $withDocuments): AdminTag
    {
        $translations = $tag->getTranslatedTags()->toArray();
        usort($translations, fn (TagTranslation $a, TagTranslation $b) => [!$a->getTranslation()->isDefaultTranslation(), $a->getTranslation()->getId()]
            <=> [!$b->getTranslation()->isDefaultTranslation(), $b->getTranslation()->getId()]);
        $parent = $tag->getParent();

        return new AdminTag(
            $tag,
            $tag->getId() ?? throw new \LogicException('Only persisted tags are exposed.'),
            $tag->getTagName(),
            AdminTag::nameOf($tag),
            $tag->getColor(),
            $tag->isVisible(),
            $tag->isLocked(),
            $tag->getPosition(),
            $parent instanceof Tag ? $parent->getId() : null,
            $tag->getChildrenOrder(),
            $tag->getChildrenOrderDirection(),
            array_map(fn (TagTranslation $translation) => [
                'id' => (int) $translation->getId(),
                'locale' => $translation->getTranslation()->getLocale(),
                'name' => $translation->getName(),
                'description' => $translation->getDescription(),
                'documents' => $withDocuments ? array_values(array_map(
                    fn (TagTranslationDocuments $usage) => $this->documentNormalizer->reference($usage->getDocument(), $translation->getTranslation()->getLocale()),
                    $translation->getTagTranslationDocuments()->toArray(),
                )) : null,
            ], $translations),
            $tag->getCreatedAt(),
            $tag->getUpdatedAt(),
        );
    }
}
