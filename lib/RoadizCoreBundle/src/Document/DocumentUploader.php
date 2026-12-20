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
 * fallback. A file imported from a URL is downloaded without reaching private networks (DownloadedFile::fromUrl), at
 * most as large as an uploaded file may be, then uploaded. A created document dispatches DocumentCreatedEvent; a reused one DocumentInFolderEvent when it was added
 * to the folder; both after the flush, inside the transaction. The stored file is deleted if the transaction rolls
 * back.
 */
final readonly class DocumentUploader
{
    private const string HASH_ALGORITHM = 'sha256';
    /** Maximum duration of an import download, in seconds. */
    private const float IMPORT_MAX_DURATION = 60.0;

    /**
     * @param class-string<DownloadedFile> $downloadedFileClass downloads imported files (a test double in tests)
     */
    public function __construct(
        private DocumentFactory $documentFactory,
        private DocumentFileRules $documentFileRules,
        private DocumentRepository $documentRepository,
        private FilesystemOperator $documentsStorage,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private DeferredEffects $deferredEffects,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private string $downloadedFileClass = DownloadedFile::class,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not upload documents or attach them to $folder
     */
    public function check(Actor $actor, File $file, ?Folder $folder = null, bool $allowDuplicates = false): CheckResult
    {
        $this->denyUnlessCanCreate($actor, $folder);

        $violations = $this->documentFileRules->validate($file);
        if (\count($violations) > 0) {
            return new CheckResult($violations);
        }
        $fileName = DocumentFileRules::fileName($file);

        $existing = $allowDuplicates ? null : $this->findReusable($actor, $file, $folder);
        if (null === $existing) {
            return new CheckResult($violations, ['documents/new' => ['from' => null, 'to' => $fileName]]);
        }
        $changes = [];
        if (null !== $folder && !$existing->getFolders()->contains($folder)) {
            $changes[sprintf('documents/%s/folders/%s', $existing->getId(), $folder->getId())] = ['from' => null, 'to' => $folder->getId()];
        }

        return new CheckResult($violations, $changes, [
            $this->translator->trans('document.upload.file_reused', ['%name%' => $existing->getFilename()]),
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
            $document->setMimeType(DocumentFileRules::mimeType($detectedMimeType, $document->getMimeType()));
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

    /**
     * Checks the URL scheme and host without any network request: the file type, its size and duplicates are only
     * known once downloaded.
     *
     * @throws AccessDeniedException when the actor may not upload documents or attach them to $folder
     */
    public function checkImport(Actor $actor, string $url, ?Folder $folder = null): CheckResult
    {
        $this->denyUnlessCanCreate($actor, $folder);
        if (!DownloadedFile::isSafeRemoteScheme($url)) {
            return new CheckResult(new ConstraintViolationList([$this->urlViolation($url, 'This value is not a valid URL.')]));
        }

        return new CheckResult(changes: ['documents/new' => ['from' => null, 'to' => $url]]);
    }

    /**
     * Downloads the file (http or https, public addresses only, at most the upload size limit and 60 seconds), then
     * uploads it. Violations of the file (its type…) are on "url".
     *
     * @throws ReadOnlyActorException          when the actor is read-only
     * @throws AccessDeniedException           when the actor may not upload documents or attach them to $folder
     * @throws ValidationFailedException       when the URL is invalid, the file cannot be downloaded, or is invalid
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    public function import(Actor $actor, string $url, ?Folder $folder = null, bool $allowDuplicates = false): Document
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkImport($actor, $url, $folder)->throwIfInvalid($url);
        $file = $this->downloadedFileClass::fromUrl($url, maxSize: (int) UploadedFile::getMaxFilesize(), maxDuration: self::IMPORT_MAX_DURATION);
        if (null === $file) {
            throw new ValidationFailedException($url, new ConstraintViolationList([$this->urlViolation($url, 'The file could not be downloaded.')]));
        }
        try {
            return $this->upload($actor, $file, $folder, $allowDuplicates);
        } catch (ValidationFailedException $exception) {
            // The downloaded file is the URL of the input: its violations are on "url".
            $violations = new ConstraintViolationList();
            foreach ($exception->getViolations() as $violation) {
                $violations->add(new ConstraintViolation($violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $url, 'url', $url, $violation->getPlural(), $violation->getCode()));
            }
            throw new ValidationFailedException($url, $violations);
        } finally {
            // Moved to the storage when stored; left in the temporary directory when refused.
            (new Filesystem())->remove($file->getPathname());
        }
    }

    /**
     * @throws AccessDeniedException
     */
    private function denyUnlessCanCreate(Actor $actor, ?Folder $folder): void
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_DOCUMENTS');
        if (null !== $folder) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::ATTACH, $folder);
        }
    }

    private function urlViolation(string $url, string $message): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $url, 'url', $url);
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

    private function log(Actor $actor, string $message, Document $document): void
    {
        $context = ['entity' => $document];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => $document->getFilename()]), $context);
    }
}
