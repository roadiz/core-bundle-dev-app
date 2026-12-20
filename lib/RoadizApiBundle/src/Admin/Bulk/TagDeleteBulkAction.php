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
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Deletes the tags of the `Tag` listing (`delete`) with their descendants, through TagManager::delete(), as the
 * back-office bulk deletion: a locked tag, or one with a descendant the actor may not delete, is refused. A selected
 * descendant of another deleted tag is deleted with it. Tagged nodes are kept: a warning counts them.
 *
 * @experimental the contract may still change
 */
final readonly class TagDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private TagManager $tagManager,
        private TransactionRunner $transactionRunner,
        private ActorAuthorizationChecker $authorizationChecker,
        private TagRepository $tagRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Tag::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public static function getNames(): array
    {
        return ['delete'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return [];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return array_values(array_filter(
            $this->tagRepository->findByIds($ids),
            fn (Tag $tag) => $this->authorizationChecker->isGranted($actor, TagVoter::READ, $tag),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof Tag);
        try {
            return $this->tagManager->checkDelete($actor, $item)->isValid();
        } catch (AccessDeniedException) {
            return false;
        }
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        foreach (self::roots($items) as $tag) {
            $check = $this->tagManager->checkDelete($actor, $tag);
            $violations->addAll($check->violations);
            $changes = [...$changes, ...$check->changes];
            $warnings = [...$warnings, ...$check->warnings];
        }

        return new CheckResult($violations, $changes, $warnings);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items): void {
            foreach (self::roots($items) as $tag) {
                $this->tagManager->delete($actor, $tag);
            }
        });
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
