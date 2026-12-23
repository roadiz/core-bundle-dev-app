<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `tags` search group: tags listed by `/api/admin/tags?search=` (tag names and translated names;
 * ROLE_ACCESS_TAGS, as TagVoter::READ), as `{id, tagName, name}`, most recently updated first.
 *
 * @internal
 */
final readonly class TagsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminTagRepository $tagRepository,
    ) {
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
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_TAGS')) {
            return [[], 0];
        }

        [$tags, $total] = $this->tagRepository->search($query->search, $offset, $limit);

        return [array_map(fn (Tag $tag) => [
            'id' => $tag->getId(),
            'tagName' => $tag->getTagName(),
            'name' => AdminTag::nameOf($tag),
            'nameLocale' => AdminTag::nameLocaleOf($tag),
            'matchLocale' => $query->matchLocale($tag->getTranslatedTags(), fn (TagTranslation $translation) => [$translation->getName()]),
        ], $tags), $total];
    }
}
