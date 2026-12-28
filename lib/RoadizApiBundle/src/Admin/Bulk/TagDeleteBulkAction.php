<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Repository\TagRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use RZ\Roadiz\CoreBundle\Tag\TagManager;

/**
 * Deletes the tags of the `Tag` listing (`delete`) with their descendants, through TagManager::delete(), as the
 * back-office bulk deletion: a locked tag, or one with a descendant the actor may not delete, is refused. A selected
 * descendant of another deleted tag is deleted with it. Tagged nodes are kept: a warning counts them.
 *
 * @extends AbstractDeleteBulkAction<Tag>
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class TagDeleteBulkAction extends AbstractDeleteBulkAction
{
    public function __construct(
        private TagManager $tagManager,
        TransactionRunner $transactionRunner,
        ActorAuthorizationChecker $authorizationChecker,
        private TagRepository $tagRepository,
    ) {
        parent::__construct($transactionRunner, $authorizationChecker);
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Tag::class;
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return $this->granted($actor, TagVoter::READ, $this->tagRepository->findByIds($ids));
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        return parent::check($actor, self::roots($items), $parameters);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        parent::apply($actor, self::roots($items), $parameters);
    }

    #[\Override]
    protected function checkDelete(Actor $actor, object $item): CheckResult
    {
        return $this->tagManager->checkDelete($actor, $item);
    }

    #[\Override]
    protected function delete(Actor $actor, object $item): void
    {
        $this->tagManager->delete($actor, $item);
    }

    /**
     * The tags without an ancestor among them: the others are deleted with their ancestor.
     *
     * @param list<object> $items
     *
     * @return list<Tag>
     */
    private static function roots(array $items): array
    {
        $tags = array_map(fn (object $item) => $item instanceof Tag ? $item : throw new \LogicException('Not a tag.'), $items);

        return array_values(array_filter(
            $tags,
            fn (Tag $tag) => [] === array_filter($tag->getParents(), fn (mixed $ancestor) => \in_array($ancestor, $tags, true)),
        ));
    }
}
