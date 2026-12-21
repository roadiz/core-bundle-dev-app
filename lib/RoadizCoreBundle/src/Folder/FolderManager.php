<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Folder;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use RZ\Roadiz\CoreBundle\EntityHandler\FolderHandler;
use RZ\Roadiz\CoreBundle\Event\Folder\FolderCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Folder\FolderDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Folder\FolderUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Model\LeafPath;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Repository\FolderTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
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
 * Creates, edits, translates, moves and deletes document folders on behalf of an actor.
 *
 * Creating votes FolderVoter::CREATE on the parent (ROLE_ACCESS_DOCUMENTS at the root), editing and translating
 * EDIT, moving MOVE on the folder and CREATE on the new parent, deleting DELETE on the folder and each of its
 * descendants. Changes are saved in one transaction. FolderCreatedEvent and FolderUpdatedEvent are dispatched after
 * the flush; FolderDeletedEvent before the removal is flushed, while the folder still has its id; all inside the
 * transaction. findOrCreateByPath() creates the missing folders of a path the same way.
 */
final readonly class FolderManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private FolderRepository $folderRepository,
        private FolderTranslationRepository $folderTranslationRepository,
        private TranslationRepository $translationRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create a folder under $parent
     */
    public function checkCreate(Actor $actor, FolderInput $input, ?Folder $parent = null): CheckResult
    {
        $this->denyUnlessCanCreateUnder($actor, $parent);

        return new CheckResult($this->validate($input), [
            'folders/new' => ['from' => null, 'to' => StringHandler::slugify($input->folderName)],
        ]);
    }

    /**
     * Creates the folder with its label in the default translation.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create a folder under $parent
     * @throws ValidationFailedException when the input is invalid or the folder name is already used
     */
    public function create(Actor $actor, FolderInput $input, ?Folder $parent = null): Folder
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreate($actor, $input, $parent)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $input, $parent): Folder {
            $folder = new Folder();
            $folder->setParent($parent);
            $this->apply($folder, $input);
            $translation = $this->translationRepository->findDefault()
                ?? throw new \LogicException('No default translation found.');
            $manager = $this->manager();
            $manager->persist($folder);
            $folderTranslation = new FolderTranslation($folder, $translation);
            // The inverse side too: the created folder is read with its translation.
            $folder->getTranslatedFolders()->add($folderTranslation);
            $manager->persist($folderTranslation);
            $manager->flush();
            $this->eventDispatcher->dispatch(new FolderCreatedEvent($folder));
            $this->log($actor, 'folder.%name%.created', $folder);

            return $folder;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the folder
     */
    public function checkUpdate(Actor $actor, Folder $folder, FolderInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::EDIT, $folder);
        $changes = [];
        $id = $folder->getId();
        foreach ([
            'folderName' => [$folder->getFolderName(), StringHandler::slugify($input->folderName)],
            'visible' => [$folder->isVisible(), $input->visible],
            'locked' => [$folder->isLocked(), $input->locked],
            'color' => [$folder->getColor(), $input->color ?? '#000000'],
        ] as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[sprintf('folders/%s/%s', $id, $field)] = ['from' => $from, 'to' => $to];
            }
        }

        return new CheckResult($this->validate($input, $folder), $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the folder
     * @throws ValidationFailedException when the input is invalid or the folder name is already used
     */
    public function update(Actor $actor, Folder $folder, FolderInput $input): Folder
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkUpdate($actor, $folder, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $folder, $input): Folder {
            $this->apply($folder, $input);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new FolderUpdatedEvent($folder));
            $this->log($actor, 'folder.%name%.updated', $folder);

            return $folder;
        });
    }

    /**
     * In the default translation, the folder name follows the label unless the folder is locked or the name is
     * already used.
     *
     * @throws AccessDeniedException when the actor may not edit the folder
     */
    public function checkTranslation(Actor $actor, Folder $folder, TranslationInterface $translation, FolderTranslationInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::EDIT, $folder);
        $folderTranslation = $this->folderTranslationRepository->findOneByFolderAndTranslation($folder, $translation);
        $changes = [];
        if ($folderTranslation?->getName() !== $input->name) {
            $changes[sprintf('folders/%s/translations/%s/name', $folder->getId(), $translation->getLocale())] = [
                'from' => $folderTranslation?->getName(),
                'to' => $input->name,
            ];
        }
        if (null !== $folderName = $this->followedFolderName($folder, $translation, $input)) {
            $changes[sprintf('folders/%s/folderName', $folder->getId())] = ['from' => $folder->getFolderName(), 'to' => $folderName];
        }

        return new CheckResult($this->validator->validate($input), $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the folder
     * @throws ValidationFailedException when the label is too long
     */
    public function updateTranslation(Actor $actor, Folder $folder, TranslationInterface $translation, FolderTranslationInput $input): FolderTranslation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $check = $this->checkTranslation($actor, $folder, $translation, $input);
        $check->throwIfInvalid($input);
        $existing = $this->folderTranslationRepository->findOneByFolderAndTranslation($folder, $translation);
        // Saved again unchanged: nothing is written, dispatched nor logged.
        if (null !== $existing && [] === $check->changes) {
            return $existing;
        }

        return $this->transactionRunner->run(function () use ($actor, $folder, $translation, $input): FolderTranslation {
            $folderTranslation = $this->folderTranslationRepository->findOneByFolderAndTranslation($folder, $translation);
            if (null === $folderTranslation) {
                $folderTranslation = new FolderTranslation($folder, $translation);
                $folder->getTranslatedFolders()->add($folderTranslation);
                $this->manager()->persist($folderTranslation);
            }
            if (null !== $this->followedFolderName($folder, $translation, $input)) {
                $folder->setFolderName($input->name);
            }
            $folderTranslation->setName($input->name);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new FolderUpdatedEvent($folder));
            $this->log($actor, 'folder.%name%.updated', $folder);

            return $folderTranslation;
        });
    }

    /**
     * @param LeafMoveInput<Folder> $input
     *
     * @throws AccessDeniedException when the actor may not move the folder or create under the new parent
     */
    public function checkMove(Actor $actor, Folder $folder, LeafMoveInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::MOVE, $folder);
        $this->denyUnlessCanCreateUnder($actor, $input->parent);

        $violations = new ConstraintViolationList();
        foreach ($input->foreignLeaves(Folder::class) as $field) {
            $violations->add($this->violation($folder, 'The "{{ field }}" item must be a folder.', $field, ['{{ field }}' => $field]));
        }
        if ($input->createsCycle($folder)) {
            $violations->add($this->violation($folder, 'A folder cannot be moved under itself or one of its descendants.', 'parent'));
        }
        foreach ($input->invalidSiblings($folder) as $field) {
            $violations->add($this->violation($folder, 'The "{{ field }}" folder must be another child of the new parent.', $field, ['{{ field }}' => $field]));
        }

        $changes = [];
        $id = $folder->getId();
        if ($folder->getParent() !== $input->parent) {
            $changes[sprintf('folders/%s/parent', $id)] = ['from' => $folder->getParent()?->getId(), 'to' => $input->parent?->getId()];
        }
        $position = $input->resolvePosition($folder->getPosition());
        if ($position !== $folder->getPosition()) {
            $changes[sprintf('folders/%s/position', $id)] = ['from' => $folder->getPosition(), 'to' => $position];
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * @param LeafMoveInput<Folder> $input
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not move the folder or create under the new parent
     * @throws ValidationFailedException when the move would create a cycle or a sibling is not under the new parent
     */
    public function move(Actor $actor, Folder $folder, LeafMoveInput $input): Folder
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkMove($actor, $folder, $input)->throwIfInvalid($folder);

        return $this->transactionRunner->run(function () use ($actor, $folder, $input): Folder {
            $folder->setPosition($input->resolvePosition($folder->getPosition()));
            $folder->setParent($input->parent);
            $manager = $this->manager();
            // Positions are renumbered once the move is applied.
            $manager->flush();
            (new FolderHandler($manager))->setFolder($folder)->cleanPositions();
            $manager->flush();
            $this->eventDispatcher->dispatch(new FolderUpdatedEvent($folder));
            $this->log($actor, 'folder.%name%.updated', $folder);

            return $folder;
        });
    }

    /**
     * A descendant the actor may not delete (a locked one) is a violation.
     *
     * @throws AccessDeniedException when the actor may not delete the folder
     */
    public function checkDelete(Actor $actor, Folder $folder): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::DELETE, $folder);
        $violations = new ConstraintViolationList();
        $changes = [];
        foreach ([$folder, ...self::descendants($folder)] as $deleted) {
            if ($deleted !== $folder && !$this->authorizationChecker->isGranted($actor, FolderVoter::DELETE, $deleted)) {
                $violations->add($this->violation($folder, 'Folder "{{ name }}" cannot be deleted.', 'children', ['{{ name }}' => $deleted->getFolderName()]));
            }
            $changes[sprintf('folders/%s', $deleted->getId())] = ['from' => $deleted->getId(), 'to' => null];
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * Deletes the folder and its descendants. Their documents are kept.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not delete the folder
     * @throws ValidationFailedException when a descendant cannot be deleted
     */
    public function delete(Actor $actor, Folder $folder): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $folder)->throwIfInvalid($folder);

        $this->transactionRunner->run(function () use ($actor, $folder): void {
            $this->eventDispatcher->dispatch(new FolderDeletedEvent($folder));
            $this->log($actor, 'folder.%name%.deleted', $folder);
            $manager = $this->manager();
            $manager->remove($folder);
            $manager->flush();
        });
    }

    /**
     * Resolves a "parent/child" path as findOrCreateByPath() does, listing the folders it would create.
     *
     * @throws AccessDeniedException when folders must be created and the actor may not create them
     */
    public function checkFindOrCreateByPath(Actor $actor, string $path): CheckResult
    {
        [$parent, $missing] = $this->resolvePath($path);
        if ([] === $missing) {
            return new CheckResult();
        }
        $this->denyUnlessCanCreateUnder($actor, $parent);
        $violations = new ConstraintViolationList();
        $changes = [];
        foreach ($missing as $name) {
            $slug = StringHandler::slugify($name);
            $input = new FolderInput($name);
            $violations->addAll($this->validate($input));
            // Two missing segments with the same slug ("photos/Photos") would collide on creation.
            if (isset($changes['folders/new/'.$slug])) {
                $violations->add($this->violation($input, 'This value is already used.', 'folderName', [], $name));
            }
            $changes['folders/new/'.$slug] = ['from' => null, 'to' => $slug];
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * Finds the folder named after the last segment of a "parent/child" path, creating it and its missing
     * ancestors (each found by its own name) when needed.
     *
     * @throws ReadOnlyActorException    when folders must be created and the actor is read-only
     * @throws AccessDeniedException     when folders must be created and the actor may not create them
     * @throws ValidationFailedException when a folder name is invalid
     */
    public function findOrCreateByPath(Actor $actor, string $path): ?Folder
    {
        [$parent, $missing] = $this->resolvePath($path);
        if ([] === $missing) {
            return $parent;
        }
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkFindOrCreateByPath($actor, $path)->throwIfInvalid($path);

        return $this->transactionRunner->run(function () use ($actor, $parent, $missing): Folder {
            foreach ($missing as $name) {
                $parent = $this->create($actor, new FolderInput($name), $parent);
            }

            return $parent;
        });
    }

    /**
     * @return array{?Folder, list<string>} the deepest existing folder of the path, and the names to create under it
     */
    private function resolvePath(string $path): array
    {
        $names = array_values(array_filter(explode('/', trim($path)), fn (string $name) => '' !== trim($name)));

        return LeafPath::resolve($names, $this->folderRepository->findOneByFolderName(...));
    }

    /**
     * @throws AccessDeniedException
     */
    private function denyUnlessCanCreateUnder(Actor $actor, ?Folder $parent): void
    {
        if (null === $parent) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_DOCUMENTS');
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::CREATE, $parent);
        }
    }

    private function validate(FolderInput $input, ?Folder $folder = null): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        $violations->addAll($this->validator->validate($input));
        // The stored name is the slug: validate it, not the raw input (" " or "!!!" slugify to "").
        $slug = StringHandler::slugify($input->folderName);
        if ('' === $slug) {
            if ('' !== $input->folderName) {
                $violations->add($this->violation($input, 'This value should not be blank.', 'folderName', [], $input->folderName));
            }

            return $violations;
        }
        if (mb_strlen($slug) > 250) {
            $violations->add($this->violation($input, 'This value is too long.', 'folderName', [], $input->folderName));
        }
        $existing = $this->folderRepository->findOneByFolderName($slug);
        if (null !== $existing && $existing !== $folder) {
            $violations->add($this->violation($input, 'This value is already used.', 'folderName', [], $input->folderName));
        }

        return $violations;
    }

    private function apply(Folder $folder, FolderInput $input): void
    {
        if ($folder->getFolderName() !== StringHandler::slugify($input->folderName)) {
            $folder->setFolderName($input->folderName);
        }
        $folder->setVisible($input->visible);
        $folder->setLocked($input->locked);
        $folder->setColor($input->color ?? '#000000');
    }

    private function followedFolderName(Folder $folder, TranslationInterface $translation, FolderTranslationInput $input): ?string
    {
        $folderName = StringHandler::slugify($input->name);
        if (
            '' === $folderName
            || $folderName === $folder->getFolderName()
            || $folder->isLocked()
            || !$translation->isDefaultTranslation()
            || null !== $this->folderRepository->findOneByFolderName($folderName)
        ) {
            return null;
        }

        return $folderName;
    }

    /**
     * @return list<Folder>
     */
    private static function descendants(Folder $folder): array
    {
        $descendants = [];
        foreach ($folder->getChildren() as $child) {
            $descendants = [...$descendants, $child, ...self::descendants($child)];
        }

        return $descendants;
    }

    private function log(Actor $actor, string $message, Folder $folder): void
    {
        $context = ['entity' => $folder];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => $folder->getFolderName()]), $context);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function violation(Folder|FolderInput $root, string $message, string $path, array $parameters = [], mixed $invalidValue = null): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, $parameters, 'validators'), $message, $parameters, $root, $path, $invalidValue);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Folder::class)
            ?? throw new \LogicException('No entity manager for folders.');
    }
}
