<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Event\Document\DocumentTranslationUpdatedEvent;
use RZ\Roadiz\CoreBundle\Form\Constraint\HexadecimalColor;
use RZ\Roadiz\CoreBundle\Form\Constraint\UniqueFilename;
use RZ\Roadiz\CoreBundle\Repository\DocumentTranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\Events\DocumentUpdatedEvent;
use RZ\Roadiz\Documents\MediaFinders\EmbedFinderFactory;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Edits the metadata of a document and its translations on behalf of an actor.
 *
 * The actor must be granted DocumentVoter::EDIT or EDIT_LIMITATIONS, then each changed value is voted: EDIT and READ
 * for most fields, plus RENAME for the file name, TOGGLE_PRIVATE for privacy and EDIT_CREATION_DATE for the creation
 * date; EDIT_LIMITATIONS alone for the copyright dates; ATTACH on each added thumbnail; folders are set through
 * DocumentFolderLinker. Translations need EDIT and READ, and are created on save only; saving an existing one
 * unchanged writes nothing. Changes are saved in one
 * transaction; DocumentUpdatedEvent and DocumentTranslationUpdatedEvent are dispatched after the flush, inside it.
 */
final readonly class DocumentUpdater
{
    /**
     * Attributes voted on the document when a field changes, EDIT and READ for the other fields.
     */
    private const array FIELD_ATTRIBUTES = [
        'filename' => [DocumentVoter::EDIT, DocumentVoter::READ, DocumentVoter::RENAME],
        'private' => [DocumentVoter::EDIT, DocumentVoter::READ, DocumentVoter::TOGGLE_PRIVATE],
        'createdAt' => [DocumentVoter::EDIT, DocumentVoter::READ, DocumentVoter::EDIT_CREATION_DATE],
        'copyrightValidSince' => [DocumentVoter::EDIT_LIMITATIONS],
        'copyrightValidUntil' => [DocumentVoter::EDIT_LIMITATIONS],
    ];

    public function __construct(
        private ValidatorInterface $validator,
        private DocumentFolderLinker $documentFolderLinker,
        private DocumentTranslationRepository $documentTranslationRepository,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private EmbedFinderFactory $embedFinderFactory,
    ) {
    }

    /**
     * Renaming or changing privacy changes the document file URL (a warning).
     *
     * @throws AccessDeniedException when the actor may not make one of the changes
     */
    public function check(Actor $actor, Document $document, DocumentUpdateInput $input): CheckResult
    {
        // Copyright dates are the only values editable without EDIT.
        if (!$this->authorizationChecker->isGranted($actor, DocumentVoter::EDIT_LIMITATIONS, $document)) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::EDIT, $document);
        }
        $fieldChanges = self::fieldChanges($document, $input);
        [$addedThumbnails, $removedThumbnails] = self::diff(self::thumbnails($document), $input->thumbnails);
        $thumbnailsChanged = [] !== $addedThumbnails || [] !== $removedThumbnails;

        $attributes = $thumbnailsChanged ? [DocumentVoter::EDIT, DocumentVoter::READ] : [];
        foreach (array_keys($fieldChanges) as $field) {
            $attributes = [...$attributes, ...(self::FIELD_ATTRIBUTES[$field] ?? [DocumentVoter::EDIT, DocumentVoter::READ])];
        }
        foreach (array_unique($attributes) as $attribute) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, $attribute, $document);
        }
        foreach ($addedThumbnails as $thumbnail) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::ATTACH, $thumbnail);
        }
        $folderCheck = self::foldersChanged($document, $input)
            ? $this->documentFolderLinker->checkSetFolders($actor, $document, $input->folders)
            : new CheckResult();

        $violations = new ConstraintViolationList();
        $violations->addAll($this->validator->validate($input));
        if (isset($fieldChanges['filename'])) {
            $violations->addAll($this->validateFilename($document, $input, (string) $fieldChanges['filename'][1]));
        }
        // Checked when changed only: a value set before (e.g. a platform since removed) never blocks other edits.
        if (isset($fieldChanges['imageAverageColor'])) {
            $violations->addAll($this->validator->startContext()->atPath('imageAverageColor')->validate($input->imageAverageColor, [new HexadecimalColor()])->getViolations());
        }
        if (isset($fieldChanges['embedPlatform']) && null !== $input->embedPlatform && '' !== $input->embedPlatform && !$this->embedFinderFactory->supports($input->embedPlatform)) {
            $violations->add($this->violation($input, 'document.embedPlatform.unknown', 'embedPlatform', ['%platforms%' => implode(', ', $this->embedFinderFactory->getPlatforms())], $input->embedPlatform));
        }
        if (isset($fieldChanges['createdAt'])) {
            $constraints = [new LessThanOrEqual('now')];
            if (null !== $document->getUpdatedAt()) {
                $constraints[] = new LessThanOrEqual($document->getUpdatedAt());
            }
            $violations->addAll($this->validator->startContext()->atPath('createdAt')->validate($input->createdAt, $constraints)->getViolations());
        }
        if ($thumbnailsChanged && null !== $document->getOriginal()) {
            $violations->add($this->violation($input, 'A thumbnail cannot have thumbnails.', 'thumbnails'));
        }
        if (\in_array($document, $addedThumbnails, true)) {
            $violations->add($this->violation($input, 'A document cannot be its own thumbnail.', 'thumbnails'));
        }

        $id = $document->getId();
        $changes = [];
        foreach ($fieldChanges as $field => [$from, $to]) {
            $changes[sprintf('documents/%s/%s', $id, $field)] = ['from' => self::json($from), 'to' => self::json($to)];
        }
        if ($thumbnailsChanged) {
            $changes[sprintf('documents/%s/thumbnails', $id)] = [
                'from' => self::ids(self::thumbnails($document)),
                'to' => self::ids($input->thumbnails),
            ];
        }
        $warnings = isset($fieldChanges['filename']) || isset($fieldChanges['private']) ? [$this->translator->trans('document.update.file_url_changes')] : [];

        return new CheckResult($violations, [...$changes, ...$folderCheck->changes], $warnings);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not make one of the changes
     * @throws ValidationFailedException when a value is invalid
     */
    public function update(Actor $actor, Document $document, DocumentUpdateInput $input): Document
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $check = $this->check($actor, $document, $input);
        $check->throwIfInvalid($input);
        if ([] === $check->changes) {
            return $document;
        }

        return $this->transactionRunner->run(function () use ($actor, $document, $input): Document {
            $wasPrivate = $document->isPrivate();
            $this->apply($document, $input);
            $this->manager()->flush();
            if (self::foldersChanged($document, $input)) {
                $this->documentFolderLinker->setFolders($actor, $document, $input->folders);
            }
            $this->eventDispatcher->dispatch(new DocumentUpdatedEvent($document));
            if ($wasPrivate !== $document->isPrivate()) {
                $this->log($actor, $document->isPrivate() ? 'document.%name%.made_private' : 'document.%name%.made_public', $document, $document);
            }
            $this->log($actor, 'document.%name%.updated', $document, $document);

            return $document;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit or read the document
     */
    public function checkTranslation(Actor $actor, Document $document, TranslationInterface $translation, DocumentTranslationInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::EDIT, $document);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::READ, $document);
        $documentTranslation = $this->documentTranslationRepository->findOneByDocumentAndTranslation($document, $translation);
        $changes = [];
        foreach ([
            'name' => [$documentTranslation?->getName(), $input->name],
            'description' => [$documentTranslation?->getDescription(), $input->description],
            'copyright' => [$documentTranslation?->getCopyright(), $input->copyright],
            'externalUrl' => [$documentTranslation?->getExternalUrl(), $input->externalUrl],
        ] as $field => [$from, $to]) {
            if (!self::isSame($from, $to)) {
                $changes[sprintf('documents/%s/translations/%s/%s', $document->getId(), $translation->getLocale(), $field)] = ['from' => $from, 'to' => $to];
            }
        }

        return new CheckResult($this->validator->validate($input), $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit or read the document
     * @throws ValidationFailedException when a value is invalid
     */
    public function updateTranslation(Actor $actor, Document $document, TranslationInterface $translation, DocumentTranslationInput $input): DocumentTranslation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $check = $this->checkTranslation($actor, $document, $translation, $input);
        $check->throwIfInvalid($input);
        $existing = $this->documentTranslationRepository->findOneByDocumentAndTranslation($document, $translation);
        if (null !== $existing && [] === $check->changes) {
            return $existing;
        }

        return $this->transactionRunner->run(function () use ($actor, $document, $translation, $input): DocumentTranslation {
            $documentTranslation = $this->documentTranslationRepository->findOneByDocumentAndTranslation($document, $translation);
            if (null === $documentTranslation) {
                $documentTranslation = new DocumentTranslation();
                $documentTranslation->setDocument($document);
                $documentTranslation->setTranslation($translation);
                // Callers read the document translations again in the same request.
                $document->addDocumentTranslation($documentTranslation);
                $this->manager()->persist($documentTranslation);
            }
            $documentTranslation->setName($input->name);
            $documentTranslation->setDescription($input->description);
            $documentTranslation->setCopyright($input->copyright);
            $documentTranslation->setExternalUrl($input->externalUrl);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new DocumentTranslationUpdatedEvent($document, $documentTranslation));
            $this->log($actor, 'document.translation.%name%.updated', $document, $documentTranslation);

            return $documentTranslation;
        });
    }

    private function validateFilename(Document $document, DocumentUpdateInput $input, string $filename): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        $violations->addAll($this->validator->startContext()->atPath('filename')->validate($filename, [
            new NotBlank(),
            new Regex(pattern: '/\.[a-z0-9]+$/i', message: 'value_is_not_a_valid_filename'),
            new UniqueFilename(['document' => $document]),
        ])->getViolations());
        // Renaming must not change how the stored file is served.
        $extension = strtolower(pathinfo($document->getFilename(), PATHINFO_EXTENSION));
        if ('' !== $filename && strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== $extension) {
            $violations->add($this->violation($input, 'filename.extensionCannotChange', 'filename', ['%extension%' => $extension], $input->filename));
        }

        return $violations;
    }

    private function apply(Document $document, DocumentUpdateInput $input): void
    {
        $changed = self::fieldChanges($document, $input);
        if (isset($changed['filename'])) {
            $document->setFilename($input->filename);
        }
        if (isset($changed['private'])) {
            $document->setPrivate($input->private);
        }
        if (isset($changed['embedId'])) {
            $document->setEmbedId($input->embedId);
        }
        if (isset($changed['embedPlatform'])) {
            $document->setEmbedPlatform($input->embedPlatform);
        }
        if (isset($changed['imageAverageColor'])) {
            $document->setImageAverageColor($input->imageAverageColor);
        }
        if (isset($changed['imageWidth'])) {
            $document->setImageWidth($input->imageWidth);
        }
        if (isset($changed['imageHeight'])) {
            $document->setImageHeight($input->imageHeight);
        }
        if (isset($changed['mediaDuration'])) {
            $document->setMediaDuration($input->mediaDuration);
        }
        if (isset($changed['imageCropAlignment'])) {
            $document->setImageCropAlignment($input->imageCropAlignment);
        }
        if (isset($changed['hotspot'])) {
            $document->setHotspot($input->hotspot);
        }
        if (isset($changed['createdAt'])) {
            $document->setCreatedAt($input->createdAt);
        }
        if (isset($changed['copyrightValidSince'])) {
            $document->setCopyrightValidSince($input->copyrightValidSince);
        }
        if (isset($changed['copyrightValidUntil'])) {
            $document->setCopyrightValidUntil($input->copyrightValidUntil);
        }
        [$added, $removed] = self::diff(self::thumbnails($document), $input->thumbnails);
        if ([] !== $added || [] !== $removed) {
            /** @var ArrayCollection<int, DocumentInterface> $thumbnails */
            $thumbnails = new ArrayCollection($input->thumbnails);
            $document->setThumbnails($thumbnails);
        }
    }

    /**
     * @return array<string, array{mixed, mixed}> current and new value of each changed field
     */
    private static function fieldChanges(Document $document, DocumentUpdateInput $input): array
    {
        $fields = [
            // The stored name is sanitized, unless it is left as it is.
            'filename' => [
                $document->getFilename(),
                $input->filename === $document->getFilename() ? $input->filename : StringHandler::cleanForFilename($input->filename),
            ],
            'private' => [$document->isPrivate(), $input->private],
            'embedId' => [$document->getEmbedId(), $input->embedId],
            'embedPlatform' => [$document->getEmbedPlatform(), $input->embedPlatform],
            'imageAverageColor' => [$document->getImageAverageColor(), $input->imageAverageColor],
            'imageWidth' => [$document->getImageWidth(), $input->imageWidth],
            'imageHeight' => [$document->getImageHeight(), $input->imageHeight],
            'mediaDuration' => [$document->getMediaDuration(), $input->mediaDuration],
            'imageCropAlignment' => [$document->getImageCropAlignment(), $input->imageCropAlignment],
            'hotspot' => [$document->getHotspot(), $input->hotspot],
            // A creation date cannot be removed.
            'createdAt' => [$document->getCreatedAt(), $input->createdAt ?? $document->getCreatedAt()],
            'copyrightValidSince' => [$document->getCopyrightValidSince(), $input->copyrightValidSince],
            'copyrightValidUntil' => [$document->getCopyrightValidUntil(), $input->copyrightValidUntil],
        ];

        return array_filter($fields, fn (array $values) => !self::isSame($values[0], $values[1]));
    }

    private static function foldersChanged(Document $document, DocumentUpdateInput $input): bool
    {
        $current = array_values(array_filter($document->getFolders()->toArray(), fn (mixed $folder) => $folder instanceof Folder));

        return self::ids($current) !== self::ids($input->folders);
    }

    /**
     * @return list<Document>
     */
    private static function thumbnails(Document $document): array
    {
        return array_values(array_filter($document->getThumbnails()->toArray(), fn (mixed $thumbnail) => $thumbnail instanceof Document));
    }

    /**
     * @template T of object
     *
     * @param list<T> $current
     * @param list<T> $next
     *
     * @return array{list<T>, list<T>} added and removed items
     */
    private static function diff(array $current, array $next): array
    {
        return [
            array_values(array_filter($next, fn (object $item) => !\in_array($item, $current, true))),
            array_values(array_filter($current, fn (object $item) => !\in_array($item, $next, true))),
        ];
    }

    /**
     * @param array<Document|Folder> $entities
     *
     * @return list<int>
     */
    private static function ids(array $entities): array
    {
        $ids = array_map(fn (Document|Folder $entity) => (int) $entity->getId(), array_values($entities));
        sort($ids);

        return $ids;
    }

    /**
     * Strict for scalars, by value for dates and arrays; null and '' are both empty.
     */
    private static function isSame(mixed $value, mixed $current): bool
    {
        if (\in_array($value, [null, ''], true) && \in_array($current, [null, ''], true)) {
            return true;
        }
        if (\is_object($value) || \is_object($current) || \is_array($value) || \is_array($current)) {
            return $value == $current;
        }

        return $value === $current;
    }

    private static function json(mixed $value): mixed
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : $value;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function violation(object $root, string $message, string $path, array $parameters = [], mixed $invalidValue = null): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, $parameters, 'validators'), $message, $parameters, $root, $path, $invalidValue);
    }

    private function log(Actor $actor, string $message, Document $document, object $entity): void
    {
        $context = ['entity' => $entity];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => (string) $document]), $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Document::class)
            ?? throw new \LogicException('No entity manager for documents.');
    }
}
