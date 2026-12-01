<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `tags` usage group of a document: tags whose translations hold it, readable with
 * TagVoter::READ, as `{id, label}` sorted by id.
 */
final readonly class DocumentTagsUsageContributor implements AdminUsageContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Document;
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
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        \assert($subject instanceof Document);

        // ponytail: loaded and voted in memory, a document is held by few tags; count in a
        // repository query if documents get used by thousands of tags.
        $tags = [];
        foreach ($subject->getTagTranslations() as $usage) {
            $tag = $usage instanceof TagTranslationDocuments ? $usage->getTagTranslation()->getTag() : null;
            if (null !== $tag && $this->authorizationChecker->isGranted(TagVoter::READ, $tag)) {
                $tags[(int) $tag->getId()] = ['id' => $tag->getId(), 'label' => AdminTag::nameOf($tag)];
            }
        }
        ksort($tags);

        return [\array_slice(array_values($tags), $offset, $limit), \count($tags)];
    }
}
