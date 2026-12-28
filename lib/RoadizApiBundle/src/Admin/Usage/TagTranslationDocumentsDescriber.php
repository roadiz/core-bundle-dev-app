<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Repository\AdminReferenceRepository;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;

/**
 * `tags` usage group of a document: tags whose translations hold it (TagTranslationDocuments),
 * readable with TagVoter::READ, as `{id, label}` sorted by id.
 *
 * @internal
 */
final readonly class TagTranslationDocumentsDescriber implements AdminReferrerDescriberInterface
{
    public function __construct(
        private AdminReferenceRepository $referenceRepository,
    ) {
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return TagTranslationDocuments::class;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'tags';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Tags';
    }

    #[\Override]
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string
    {
        $qb->innerJoin($alias.'.tagTranslation', $alias.'_tt')->innerJoin($alias.'_tt.tag', $alias.'_tag');
        $item = $alias.'_tag.id';

        // ponytail: every tag is voted on, a document is held by few tags.
        return $this->referenceRepository->restrictToGranted($qb, $item, Tag::class, TagVoter::READ) ? $item : null;
    }

    #[\Override]
    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array
    {
        return array_map(
            fn (Tag $tag) => ['id' => $tag->getId(), 'label' => AdminTag::nameOf($tag), 'labelLocale' => AdminTag::nameLocaleOf($tag)],
            $this->referenceRepository->findItems($qb, $item, Tag::class, $offset, $limit),
        );
    }
}
