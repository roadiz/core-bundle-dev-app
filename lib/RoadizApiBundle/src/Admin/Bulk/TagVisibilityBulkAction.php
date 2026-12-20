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
use RZ\Roadiz\CoreBundle\Tag\TagInput;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Shows (`show`) or hides (`hide`) the tags of the `Tag` listing, through TagManager::update(): each tag needs
 * TagVoter::EDIT and settings TagManager accepts (else refused). Tags already in this visibility are granted but left
 * unchanged.
 *
 * @experimental the contract may still change
 */
final readonly class TagVisibilityBulkAction implements AdminBulkActionInterface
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
        return ['show', 'hide'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return ['visible' => 'show' === $name];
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
            return $this->tagManager->checkUpdate($actor, $item, self::input($item, $parameters))->isValid();
        } catch (AccessDeniedException) {
            return false;
        }
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        foreach (self::tags($items) as $tag) {
            $check = $this->tagManager->checkUpdate($actor, $tag, self::input($tag, $parameters));
            $violations->addAll($check->violations);
            $changes = [...$changes, ...$check->changes];
        }

        return new CheckResult($violations, $changes);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items, $parameters): void {
            foreach (self::tags($items) as $tag) {
                $this->tagManager->update($actor, $tag, self::input($tag, $parameters));
            }
        });
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function input(Tag $tag, array $parameters): TagInput
    {
        $input = TagInput::fromTag($tag);
        $input->visible = true === ($parameters['visible'] ?? null);

        return $input;
    }

    /**
     * @param list<object> $items
     *
     * @return list<Tag>
     */
    private static function tags(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Tag ? $item : throw new \LogicException('Not a tag.'), $items);
    }
}
