<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Tag ids of a write body: a tag the user may read (TagVoter::READ, as `/api/admin/tags/{id}`) or attach to a node
 * (TagVoter::ATTACH, as the back-office node tags form), else a 404.
 */
final readonly class AdminTagReferences
{
    public function __construct(
        private AdminTagRepository $tagRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @throws NotFoundHttpException when the tag does not exist or is not readable
     */
    public function get(int $id): Tag
    {
        $tag = $this->tagRepository->find($id);
        if (null === $tag || !$this->isAccessible($tag)) {
            throw new NotFoundHttpException(\sprintf('Tag %d not found.', $id));
        }

        return $tag;
    }

    public function isAccessible(Tag $tag): bool
    {
        return $this->authorizationChecker->isGranted(TagVoter::READ, $tag) || $this->authorizationChecker->isGranted(TagVoter::ATTACH, $tag);
    }
}
