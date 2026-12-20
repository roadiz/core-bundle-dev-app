<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tag;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\EntityHandler\TagHandler;
use RZ\Roadiz\CoreBundle\Event\Tag\TagCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Tag\TagDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Tag\TagUpdatedEvent;
use RZ\Roadiz\CoreBundle\Form\Constraint\HexadecimalColor;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Model\LeafPath;
use RZ\Roadiz\CoreBundle\Repository\NodesTagsRepository;
use RZ\Roadiz\CoreBundle\Repository\TagRepository;
use RZ\Roadiz\CoreBundle\Repository\TagTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, edits, translates, moves and deletes tags on behalf of an actor.
 *
 * Creating votes TagVoter::CREATE on the parent (ROLE_ACCESS_TAGS at the root), editing EDIT, translating EDIT and
 * DocumentVoter::ATTACH on each added document, moving EDIT on the tag and CREATE on the new parent, deleting DELETE on the tag and each of its descendants. Changes are saved in one
 * transaction. TagCreatedEvent and TagUpdatedEvent are dispatched after the flush; TagDeletedEvent before the removal
 * is flushed, while the tag still has its id; all inside the transaction. findOrCreateByPath() creates the missing
 * tags of a path the same way.
 */
final readonly class TagManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private TagRepository $tagRepository,
        private TagTranslationRepository $tagTranslationRepository,
        private NodesTagsRepository $nodesTagsRepository,
        private TranslationRepository $translationRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create a tag under $parent
     */
    public function checkCreate(Actor $actor, TagInput $input, ?Tag $parent = null): CheckResult
    {
        $this->denyUnlessCanCreateUnder($actor, $parent);

        return new CheckResult($this->validate($input), [
            'tags/new' => ['from' => null, 'to' => StringHandler::slugify($input->tagName)],
        ]);
    }

    /**
     * Creates the tag at the last position under $parent, named after its tag name in the default translation.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create a tag under $parent
     * @throws ValidationFailedException when the input is invalid or the tag name is already used
     */
    public function create(Actor $actor, TagInput $input, ?Tag $parent = null): Tag
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreate($actor, $input, $parent)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $input, $parent): Tag {
            $tag = new Tag();
            $tag->setParent($parent);
            $tag->setPosition($this->tagRepository->findLatestPositionInParent($parent) + 1);
            $this->apply($tag, $input);
            $translation = $this->translationRepository->findDefault()
                ?? throw new \LogicException('No default translation found.');
            $tagTranslation = new TagTranslation($tag, $translation);
            $tagTranslation->setName(self::label($input->tagName));
            // The inverse side too: the created tag is read with its translation.
            $tag->getTranslatedTags()->add($tagTranslation);
            $manager = $this->manager();
            $manager->persist($tag);
            $manager->persist($tagTranslation);
            $manager->flush();
            $this->eventDispatcher->dispatch(new TagCreatedEvent($tag));
            $this->log($actor, 'tag.%name%.created', $tag);

            return $tag;
        });
    }

    /**
     * Each name becomes a tag: a blank list, a name already used or two names with the same tag name are violations.
     *
     * @param list<string> $names
     *
     * @throws AccessDeniedException when the actor may not create a tag under $parent
     */
    public function checkCreateMany(Actor $actor, array $names, ?Tag $parent = null): CheckResult
    {
        $this->denyUnlessCanCreateUnder($actor, $parent);
        $violations = new ConstraintViolationList();
        $names = self::labels($names);
        if ([] === $names) {
            $violations->add($this->violation($names, 'This value should not be blank.', 'names', [], $names));
        }
        $changes = [];
        foreach ($names as $name) {
            $slug = StringHandler::slugify($name);
            $violations->addAll($this->validateName($name, $names, 'names'));
            if (isset($changes['tags/new/'.$slug])) {
                $violations->add($this->violation($names, 'Tag name "{{ name }}" is given twice.', 'names', ['{{ name }}' => $slug], $name));
            }
            $changes['tags/new/'.$slug] = ['from' => null, 'to' => $slug];
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * Creates one tag per name under $parent, in the given order after its last child, or none if any is invalid.
     *
     * @param list<string> $names
     *
     * @return list<Tag>
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create a tag under $parent
     * @throws ValidationFailedException when a name is invalid or already used
     */
    public function createMany(Actor $actor, array $names, ?Tag $parent = null): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreateMany($actor, $names, $parent)->throwIfInvalid($names);

        return $this->transactionRunner->run(fn (): array => array_map(
            fn (string $name): Tag => $this->create($actor, new TagInput($name), $parent),
            self::labels($names),
        ));
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the tag
     */
    public function checkUpdate(Actor $actor, Tag $tag, TagInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::EDIT, $tag);
        $changes = [];
        $id = $tag->getId();
        foreach ([
            'tagName' => [$tag->getTagName(), StringHandler::slugify($input->tagName)],
            'visible' => [$tag->isVisible(), $input->visible],
            'locked' => [$tag->isLocked(), $input->locked],
            'color' => [$tag->getColor(), $input->color ?? '#000000'],
            'childrenOrder' => [$tag->getChildrenOrder(), $input->childrenOrder],
            'childrenOrderDirection' => [$tag->getChildrenOrderDirection(), $input->childrenOrderDirection],
        ] as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[sprintf('tags/%s/%s', $id, $field)] = ['from' => $from, 'to' => $to];
            }
        }

        return new CheckResult($this->validate($input, $tag), $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the tag
     * @throws ValidationFailedException when the input is invalid or the tag name is already used
     */
    public function update(Actor $actor, Tag $tag, TagInput $input): Tag
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkUpdate($actor, $tag, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $tag, $input): Tag {
            $this->apply($tag, $input);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new TagUpdatedEvent($tag));
            $this->log($actor, 'tag.%name%.updated', $tag);

            return $tag;
        });
    }

    /**
     * In the default translation, the tag name follows the translated name unless the tag is locked or the name is
     * already used. Documents already linked to the translation are kept without any vote.
     *
     * @throws AccessDeniedException when the actor may not edit the tag or attach an added document
     */
    public function checkTranslation(Actor $actor, Tag $tag, TranslationInterface $translation, TagTranslationInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::EDIT, $tag);
        $tagTranslation = $this->tagTranslationRepository->findOneByTagAndTranslation($tag, $translation);
        $documents = TagTranslationInput::documents($tagTranslation);
        foreach ($input->documents as $document) {
            if (!\in_array($document, $documents, true)) {
                $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::ATTACH, $document);
            }
        }

        $path = sprintf('tags/%s/translations/%s/', $tag->getId(), $translation->getLocale());
        $changes = [];
        foreach ([
            'name' => [$tagTranslation?->getName(), $input->name],
            'description' => [$tagTranslation?->getDescription(), $input->description],
            'documents' => [self::ids($documents), self::ids($input->documents)],
        ] as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[$path.$field] = ['from' => $from, 'to' => $to];
            }
        }
        if (null !== $tagName = $this->followedTagName($tag, $translation, $input)) {
            $changes[sprintf('tags/%s/tagName', $tag->getId())] = ['from' => $tag->getTagName(), 'to' => $tagName];
        }

        return new CheckResult($this->validator->validate($input), $changes);
    }

    /**
     * Creates the translation when missing.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the tag or attach an added document
     * @throws ValidationFailedException when the name is blank or too long
     */
    public function updateTranslation(Actor $actor, Tag $tag, TranslationInterface $translation, TagTranslationInput $input): TagTranslation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkTranslation($actor, $tag, $translation, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $tag, $translation, $input): TagTranslation {
            $tagTranslation = $this->tagTranslationRepository->findOneByTagAndTranslation($tag, $translation);
            if (null === $tagTranslation) {
                $tagTranslation = new TagTranslation($tag, $translation);
                $tag->getTranslatedTags()->add($tagTranslation);
                $this->manager()->persist($tagTranslation);
            }
            if (null !== $this->followedTagName($tag, $translation, $input)) {
                $tag->setTagName($input->name);
            }
            $tagTranslation->setName($input->name);
            $tagTranslation->setDescription($input->description);
            if (self::ids(TagTranslationInput::documents($tagTranslation)) !== self::ids($input->documents)) {
                $links = $tagTranslation->getTagTranslationDocuments();
                $links->clear();
                foreach ($input->documents as $position => $document) {
                    $link = new TagTranslationDocuments($tagTranslation, $document);
                    $link->setPosition($position);
                    $links->add($link);
                }
            }
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new TagUpdatedEvent($tag));
            $this->log($actor, 'tag.%name%.updated', $tag);

            return $tagTranslation;
        });
    }

    /**
     * @param LeafMoveInput<Tag> $input
     *
     * @throws AccessDeniedException when the actor may not edit the tag or create under the new parent
     */
    public function checkMove(Actor $actor, Tag $tag, LeafMoveInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::EDIT, $tag);
        $this->denyUnlessCanCreateUnder($actor, $input->parent);

        $violations = new ConstraintViolationList();
        foreach ($input->foreignLeaves(Tag::class) as $field) {
            $violations->add($this->violation($tag, 'The "{{ field }}" item must be a tag.', $field, ['{{ field }}' => $field]));
        }
        if ($input->createsCycle($tag)) {
            $violations->add($this->violation($tag, 'A tag cannot be moved under itself or one of its descendants.', 'parent'));
        }
        foreach ($input->invalidSiblings($tag) as $field) {
            $violations->add($this->violation($tag, 'The "{{ field }}" tag must be another child of the new parent.', $field, ['{{ field }}' => $field]));
        }

        $changes = [];
        $id = $tag->getId();
        if ($tag->getParent() !== $input->parent) {
            $changes[sprintf('tags/%s/parent', $id)] = ['from' => $tag->getParent()?->getId(), 'to' => $input->parent?->getId()];
        }
        $position = $input->resolvePosition($tag->getPosition());
        if ($position !== $tag->getPosition()) {
            $changes[sprintf('tags/%s/position', $id)] = ['from' => $tag->getPosition(), 'to' => $position];
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * Moves the tag, then renumbers the positions of its new siblings.
     *
     * @param LeafMoveInput<Tag> $input
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the tag or create under the new parent
     * @throws ValidationFailedException when the move would create a cycle or a sibling is not under the new parent
     */
    public function move(Actor $actor, Tag $tag, LeafMoveInput $input): Tag
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkMove($actor, $tag, $input)->throwIfInvalid($tag);

        return $this->transactionRunner->run(function () use ($actor, $tag, $input): Tag {
            $tag->setPosition($input->resolvePosition($tag->getPosition()));
            $tag->setParent($input->parent);
            $manager = $this->manager();
            // Positions are renumbered once the move is applied.
            $manager->flush();
            (new TagHandler($manager))->setTag($tag)->cleanPositions();
            $manager->flush();
            $this->eventDispatcher->dispatch(new TagUpdatedEvent($tag));
            $this->log($actor, 'tag.%name%.updated', $tag);

            return $tag;
        });
    }

    /**
     * A descendant the actor may not delete (a locked one) is a violation. Tagged nodes are kept, without these tags.
     *
     * @throws AccessDeniedException when the actor may not delete the tag
     */
    public function checkDelete(Actor $actor, Tag $tag): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::DELETE, $tag);
        $violations = new ConstraintViolationList();
        $changes = [];
        $deleted = [$tag, ...self::descendants($tag)];
        foreach ($deleted as $deletedTag) {
            if ($deletedTag !== $tag && !$this->authorizationChecker->isGranted($actor, TagVoter::DELETE, $deletedTag)) {
                $violations->add($this->violation($tag, 'Tag "{{ name }}" cannot be deleted.', 'children', ['{{ name }}' => $deletedTag->getTagName()]));
            }
            $changes[sprintf('tags/%s', $deletedTag->getId())] = ['from' => $deletedTag->getId(), 'to' => null];
        }
        $taggedNodes = $this->nodesTagsRepository->countNodesTaggedWith($deleted);
        $warnings = $taggedNodes > 0 ? [$this->translator->trans('tag.delete.nodes_lose_tags', ['%count%' => $taggedNodes])] : [];

        return new CheckResult($violations, $changes, $warnings);
    }

    /**
     * Deletes the tag, its descendants and their translations. Tagged nodes are kept.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not delete the tag
     * @throws ValidationFailedException when a descendant cannot be deleted
     */
    public function delete(Actor $actor, Tag $tag): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $tag)->throwIfInvalid($tag);

        $this->transactionRunner->run(function () use ($actor, $tag): void {
            $this->eventDispatcher->dispatch(new TagDeletedEvent($tag));
            $this->log($actor, 'tag.%name%.deleted', $tag);
            $manager = $this->manager();
            $manager->remove($tag);
            $manager->flush();
        });
    }

    /**
     * Resolves a "parent/child" path as findOrCreateByPath() does, listing the tags it would create: a blank tag
     * name or two segments with the same tag name are violations.
     *
     * @throws AccessDeniedException when tags must be created and the actor may not create them
     */
    public function checkFindOrCreateByPath(Actor $actor, string $path): CheckResult
    {
        [$parent, $missing] = $this->resolvePath($path);

        return [] === $missing ? new CheckResult() : $this->checkCreateMany($actor, $missing, $parent);
    }

    /**
     * Finds the tag named after the last segment of a "parent/child" path (by tag name or translated name), without
     * any vote. Its missing ancestors and itself are created as create() does, each one at the end of its parent.
     *
     * @throws ReadOnlyActorException    when tags must be created and the actor is read-only
     * @throws AccessDeniedException     when tags must be created and the actor may not create them
     * @throws ValidationFailedException when a tag name to create is invalid
     */
    public function findOrCreateByPath(Actor $actor, string $path): ?Tag
    {
        [$parent, $missing] = $this->resolvePath($path);
        if ([] === $missing) {
            return $parent;
        }
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreateMany($actor, $missing, $parent)->throwIfInvalid($path);

        return $this->transactionRunner->run(function () use ($actor, $parent, $missing): Tag {
            foreach ($missing as $name) {
                $parent = $this->create($actor, new TagInput($name), $parent);
            }

            return $parent;
        });
    }

    /**
     * @return array{?Tag, list<string>} the deepest existing tag of the path, and the names to create under it
     */
    private function resolvePath(string $path): array
    {
        return LeafPath::resolve(self::labels(explode('/', $path)), $this->tagRepository->findByPath(...));
    }

    /**
     * @throws AccessDeniedException
     */
    private function denyUnlessCanCreateUnder(Actor $actor, ?Tag $parent): void
    {
        if (null === $parent) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_TAGS');
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::CREATE, $parent);
        }
    }

    private function validate(TagInput $input, ?Tag $tag = null): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        $violations->addAll($this->validator->validate($input));
        // Checked when changed only: a color stored before (e.g. imported) never blocks other edits.
        if (null !== $input->color && $input->color !== $tag?->getColor()) {
            $violations->addAll($this->validator->startContext()->atPath('color')->validate($input->color, [new HexadecimalColor()])->getViolations());
        }
        if ('' !== $input->tagName) {
            $violations->addAll($this->validateName($input->tagName, $input, 'tagName', $tag));
        }

        return $violations;
    }

    /**
     * The stored name is the slug: validate it, not the raw input (" " or "!!!" slugify to "").
     */
    private function validateName(string $name, mixed $root, string $path, ?Tag $tag = null): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        $slug = StringHandler::slugify($name);
        if ('' === $slug) {
            $violations->add($this->violation($root, 'This value should not be blank.', $path, [], $name));

            return $violations;
        }
        // Same limit as TagInput on the raw name, and on the stored slug.
        if (mb_strlen($name) > 250 || mb_strlen($slug) > 250) {
            $violations->add($this->violation($root, 'This value is too long.', $path, [], $name));
        }
        $existing = $this->tagRepository->findOneByTagName($slug);
        if (null !== $existing && $existing !== $tag) {
            $violations->add('tagName' === $path
                ? $this->violation($root, 'This value is already used.', $path, [], $name)
                : $this->violation($root, 'Tag name "{{ name }}" is already used.', $path, ['{{ name }}' => $slug], $name));
        }

        return $violations;
    }

    private function apply(Tag $tag, TagInput $input): void
    {
        if ($tag->getTagName() !== StringHandler::slugify($input->tagName)) {
            $tag->setTagName($input->tagName);
        }
        $tag->setVisible($input->visible);
        $tag->setLocked($input->locked);
        $tag->setColor($input->color ?? '#000000');
        $tag->setChildrenOrder($input->childrenOrder);
        $tag->setChildrenOrderDirection($input->childrenOrderDirection);
    }

    private function followedTagName(Tag $tag, TranslationInterface $translation, TagTranslationInput $input): ?string
    {
        $tagName = StringHandler::slugify($input->name);
        if (
            '' === $tagName
            || $tagName === $tag->getTagName()
            || $tag->isLocked()
            || !$translation->isDefaultTranslation()
            || null !== $this->tagRepository->findOneByTagName($tagName)
        ) {
            return null;
        }

        return $tagName;
    }

    /**
     * @param list<Document> $documents
     *
     * @return list<int|string|null>
     */
    private static function ids(array $documents): array
    {
        return array_map(fn (Document $document) => $document->getId(), $documents);
    }

    private static function label(string $name): string
    {
        return strip_tags(trim($name));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> the non-blank labels
     */
    private static function labels(array $names): array
    {
        return array_values(array_filter(array_map(self::label(...), $names), fn (string $name) => '' !== $name));
    }

    /**
     * @return list<Tag>
     */
    private static function descendants(Tag $tag): array
    {
        $descendants = [];
        foreach ($tag->getChildren() as $child) {
            $descendants = [...$descendants, $child, ...self::descendants($child)];
        }

        return $descendants;
    }

    private function log(Actor $actor, string $message, Tag $tag): void
    {
        $context = ['entity' => $tag];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => $tag->getTagName()]), $context);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function violation(mixed $root, string $message, string $path, array $parameters = [], mixed $invalidValue = null): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, $parameters, 'validators'), $message, $parameters, $root, $path, $invalidValue);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Tag::class)
            ?? throw new \LogicException('No entity manager for tags.');
    }
}
