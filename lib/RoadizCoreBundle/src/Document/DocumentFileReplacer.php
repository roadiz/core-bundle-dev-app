<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\Events\DocumentFileUpdatedEvent;
use RZ\Roadiz\Documents\Events\DocumentUpdatedEvent;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Replaces the file of a document on behalf of an actor.
 *
 * Votes DocumentVoter::EDIT and READ. The new file is stored in a new folder, with its MIME type detected from its
 * content; the previous file is deleted once the change is committed (DocumentStorageSubscriber), or kept as a new
 * "original_" document, which also takes over the raw document (a clone: no DocumentCreatedEvent, which would process
 * its raw again); a raw document which is not kept is deleted. DocumentFileUpdatedEvent and DocumentUpdatedEvent are
 * dispatched after the flush, inside the transaction. The file hash is recomputed, the image size read from the file
 * header. New files are deleted if the transaction rolls back.
 *
 * The previous file of a custom form attachment (Document::isCustomFormAttachment()) is never kept: the copy would
 * have no link with the answer, so it would neither be read with its rights nor deleted with it. Asking for it is a
 * violation on "keepPrevious".
 */
final readonly class DocumentFileReplacer
{
    public function __construct(
        private DocumentFactory $documentFactory,
        private DocumentFileRules $documentFileRules,
        private DocumentSizeReader $documentSizeReader,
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
     * @throws AccessDeniedException when the actor may not edit or read the document
     */
    public function check(Actor $actor, Document $document, File $file, bool $keepPrevious = false): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::EDIT, $document);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::READ, $document);
        $violations = $this->documentFileRules->validate($file);
        if ($keepPrevious && $document->isCustomFormAttachment()) {
            $violations->add(new ConstraintViolation(
                $this->translator->trans('document.custom_form_attachment.cannot_keep_previous', [], 'validators'),
                'document.custom_form_attachment.cannot_keep_previous',
                [],
                $document,
                'keepPrevious',
                $keepPrevious,
            ));
        }
        $changes = [
            sprintf('documents/%s/filename', $document->getId()) => [
                'from' => $document->getFilename(),
                'to' => DocumentFileRules::fileName($file),
            ],
        ];
        if ($keepPrevious && $document->isLocal()) {
            // A copy of the current file, named "original_<unique id>_<filename>".
            $changes['documents/new'] = ['from' => null, 'to' => $document->getFilename()];
        }

        return new CheckResult($violations, $changes, [$this->translator->trans('document.update.file_url_changes')]);
    }

    /**
     * @param bool $keepPrevious keep the previous file (and the raw document) as a new "original_" document
     *
     * @throws ReadOnlyActorException          when the actor is read-only
     * @throws AccessDeniedException           when the actor may not edit or read the document
     * @throws ValidationFailedException       when the file is invalid, its type not allowed, or $keepPrevious set for a
     *                                         custom form attachment
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    public function replace(Actor $actor, Document $document, File $file, bool $keepPrevious = false): Document
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $document, $file, $keepPrevious)->throwIfInvalid($file);

        return $this->transactionRunner->run(function () use ($actor, $document, $file, $keepPrevious): Document {
            $previous = $keepPrevious && $document->isLocal() ? $this->keepPrevious($document) : null;
            $raw = $document->getRawDocument();
            if (null === $previous && null !== $raw) {
                // The raw document is the previous original: the raw handler would downscale it over the new file.
                $document->setRawDocument(null);
                $this->manager()->flush();
                $this->manager()->remove($raw);
            }

            // Read before the factory moves the file away.
            $detectedMimeType = $file->getMimeType();
            // Also replaces the hash, and clears the size and duration of the previous file.
            $this->documentFactory->replaceFile($document, $file);
            $document->setMimeType(DocumentFileRules::mimeType($detectedMimeType, $document->getMimeType()));
            $path = $document->getMountPath();
            if (null !== $path) {
                // The replacing file is always stored in a new folder.
                $this->deferredEffects->onRollback(fn () => $this->documentsStorage->deleteDirectory(\dirname($path)));
            }
            // From the header only, when certain: callers such as the adjust editor answer with it. Not for an embed,
            // whose size the handler keeps once set: left at 0, it is decoded by the handler.
            if (!$document->isEmbed()) {
                $this->documentSizeReader->readFromHeader($document);
            }
            $this->manager()->flush();

            $this->eventDispatcher->dispatch(new DocumentFileUpdatedEvent($document));
            $this->eventDispatcher->dispatch(new DocumentUpdatedEvent($document));
            $this->log($actor, $document);

            return $document;
        });
    }

    /**
     * Copies the current file to a new document, which takes over the raw document.
     *
     * @throws FilesystemException
     */
    private function keepPrevious(Document $document): Document
    {
        $currentPath = $document->getMountPath() ?? throw new \RuntimeException('Document has no mount path.');
        $previous = clone $document;
        $previous->setFilename(self::previousFilename($document));
        $previousPath = $previous->getMountPath() ?? throw new \RuntimeException('Document has no mount path.');

        $raw = $document->getRawDocument();
        if (null !== $raw) {
            // A raw document belongs to one document only: detach it before the new document takes it.
            $document->setRawDocument(null);
            $this->manager()->flush();
            $previous->setRawDocument($raw);
        }
        $this->documentsStorage->copy($currentPath, $previousPath);
        $this->deferredEffects->onRollback(function () use ($previousPath): void {
            if ($this->documentsStorage->fileExists($previousPath)) {
                $this->documentsStorage->delete($previousPath);
            }
        });
        $this->manager()->persist($previous);

        return $previous;
    }

    private static function previousFilename(Document $document): string
    {
        return 'original_'.uniqid().'_'.$document->getFilename();
    }

    private function log(Actor $actor, Document $document): void
    {
        $this->logger->info($this->translator->trans('document.file.%name%.updated', ['%name%' => (string) $document]), $actor->logContext($document));
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Document::class)
            ?? throw new \LogicException('No entity manager for documents.');
    }
}
