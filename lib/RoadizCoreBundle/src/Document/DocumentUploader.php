<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\DownloadedFile;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates a document from an uploaded file on behalf of an actor.
 *
 * Votes ROLE_ACCESS_DOCUMENTS, and FolderVoter::ATTACH on the target folder. A file already stored (same hash) is
 * not stored twice: its public document is reused when the actor may read it (and edit it, to add it to a folder),
 * else a duplicate is created. The MIME type is detected from the file content, the declared one being only a
 * fallback. A created document dispatches DocumentCreatedEvent; a reused one DocumentInFolderEvent when it was added
 * to the folder; both after the flush, inside the transaction. The stored file is deleted if the transaction rolls
 * back.
 */
final readonly class DocumentUploader
{
    private const string HASH_ALGORITHM = 'sha256';

    public function __construct(
        private DocumentFactory $documentFactory,
        private DocumentRepository $documentRepository,
        private FilesystemOperator $documentsStorage,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private DeferredEffects $deferredEffects,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not upload documents or attach them to $folder
     */
    public function check(Actor $actor, File $file, ?Folder $folder = null, bool $allowDuplicates = false): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_DOCUMENTS');
        if (null !== $folder) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::ATTACH, $folder);
        }

        $violations = new ConstraintViolationList();
        if ($file instanceof UploadedFile && !$file->isValid()) {
            $violations->add(new ConstraintViolation($file->getErrorMessage(), null, [], $file, 'file', null));

            return new CheckResult($violations);
        }
        $fileName = self::fileName($file);
        if (!$this->documentFactory->isFilenameAllowed($fileName)) {
            $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $violations->add(new ConstraintViolation(
                sprintf('Files with the "%s" extension are not allowed.', $extension),
                'document.type_not_allowed',
                ['%extension%' => $extension],
                $file,
                'file',
                $fileName,
            ));

            return new CheckResult($violations);
        }

        $existing = $allowDuplicates ? null : $this->findReusable($actor, $file, $folder);
        if (null === $existing) {
            return new CheckResult($violations, ['documents/new' => ['from' => null, 'to' => $fileName]]);
        }
        $changes = [];
        if (null !== $folder && !$existing->getFolders()->contains($folder)) {
            $changes[sprintf('documents/%s/folders/%s', $existing->getId(), $folder->getId())] = ['from' => null, 'to' => $folder->getId()];
        }

        return new CheckResult($violations, $changes, [
            sprintf('This file is already stored: document "%s" is reused.', $existing->getFilename()),
        ]);
    }

    /**
     * The uploaded file is moved to the document storage, or deleted when an existing document is reused.
     *
     * @throws ReadOnlyActorException          when the actor is read-only
     * @throws AccessDeniedException           when the actor may not upload documents or attach them to $folder
     * @throws ValidationFailedException       when the file is invalid or its type not allowed
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    public function upload(Actor $actor, File $file, ?Folder $folder = null, bool $allowDuplicates = false): Document
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $file, $folder, $allowDuplicates)->throwIfInvalid($file);

        $existing = $allowDuplicates ? null : $this->findReusable($actor, $file, $folder);
        if (null !== $existing) {
            $document = $this->transactionRunner->run(fn (): Document => $this->reuse($actor, $existing, $folder));
            (new Filesystem())->remove($file->getPathname());

            return $document;
        }

        return $this->transactionRunner->run(function () use ($actor, $file, $folder): Document {
            // Read before the factory moves the file away.
            $detectedMimeType = $file->getMimeType();
            $document = $this->documentFactory->createFromFile($file, $folder, true);
            if (!$document instanceof Document) {
                throw new \RuntimeException('The uploaded file is not valid.');
            }
            $document->setMimeType(self::mimeType($detectedMimeType, $document->getMimeType()));
            $path = $document->getMountPath();
            if (null !== $path) {
                // A new document file is always stored in a new folder.
                $this->deferredEffects->onRollback(fn () => $this->documentsStorage->deleteDirectory(\dirname($path)));
            }
            $this->managerRegistry->getManagerForClass(Document::class)?->flush();
            $this->eventDispatcher->dispatch(new DocumentCreatedEvent($document));
            $this->log($actor, 'document.%name%.uploaded', $document);

            return $document;
        });
    }

    private function reuse(Actor $actor, Document $document, ?Folder $folder): Document
    {
        if (null === $folder || $document->getFolders()->contains($folder)) {
            return $document;
        }
        $document->addFolder($folder);
        $this->managerRegistry->getManagerForClass(Document::class)?->flush();
        $this->eventDispatcher->dispatch(new DocumentInFolderEvent($document));
        $this->log($actor, 'document.%name%.updated', $document);

        return $document;
    }

    /**
     * The public document already storing this file, if the actor may read it (and edit it, to add it to $folder).
     */
    private function findReusable(Actor $actor, File $file, ?Folder $folder): ?Document
    {
        $hash = hash_file(self::HASH_ALGORITHM, $file->getPathname());
        if (false === $hash) {
            return null;
        }
        $existing = $this->documentRepository->findOneByHashAndAlgorithm($hash, self::HASH_ALGORITHM);
        // Never reuse a private document: its file and metadata must not be shared with the uploader.
        if (null === $existing || $existing->isPrivate()) {
            return null;
        }
        // A raw document is served through its downscaled version.
        $downscaled = $existing->getDownscaledDocument();
        if ($downscaled instanceof Document) {
            $existing = $downscaled;
        }
        if (
            !$this->authorizationChecker->isGranted($actor, DocumentVoter::READ, $existing)
            || (null !== $folder && !$this->authorizationChecker->isGranted($actor, DocumentVoter::EDIT, $existing))
        ) {
            return null;
        }

        return $existing;
    }

    /**
     * The detected MIME type, unless it says nothing or would turn a file into an SVG the factory did not sanitize.
     */
    private static function mimeType(?string $detected, string $declared): string
    {
        if ('image/svg+xml' === $declared || null === $detected || 'image/svg+xml' === $detected) {
            return '' !== $declared ? $declared : ($detected ?? 'application/octet-stream');
        }
        if ('application/octet-stream' === $detected && '' !== $declared) {
            return $declared;
        }

        return $detected;
    }

    private static function fileName(File $file): string
    {
        return match (true) {
            $file instanceof UploadedFile => $file->getClientOriginalName(),
            $file instanceof DownloadedFile && '' !== (string) $file->getOriginalFilename() => (string) $file->getOriginalFilename(),
            default => $file->getFilename(),
        };
    }

    private function log(Actor $actor, string $message, Document $document): void
    {
        $context = ['entity' => $document];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => $document->getFilename()]), $context);
    }
}
