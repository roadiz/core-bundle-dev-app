<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\Events\DocumentDeletedEvent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Deletes documents, with their raw document, on behalf of an actor. Their thumbnails are kept, without original,
 * except those of a custom form attachment, deleted with it: without original, they would lose their link with the
 * answer, and its rights (Document::isCustomFormAttachment()). Such a thumbnail is kept too when it is still used
 * (DocumentRepository::findUsedIds()) and either public or attached to another answer, unless it is one of the given
 * documents.
 *
 * Votes DocumentVoter::DELETE on each deleted document, raw documents and thumbnails included. Deletions are saved in
 * one transaction; DocumentDeletedEvent is dispatched for each deleted document before the flush, while it still has
 * its id. Stored files are deleted once the deletion is committed (DocumentStorageSubscriber).
 */
final readonly class DocumentDeleter
{
    public function __construct(
        private DocumentRepository $documentRepository,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not delete the document or its raw document
     */
    public function check(Actor $actor, Document $document): CheckResult
    {
        return $this->checkMany($actor, [$document]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the document or its raw document
     */
    public function delete(Actor $actor, Document $document): void
    {
        $this->deleteMany($actor, [$document]);
    }

    /**
     * A document still used (any declared reference, bundles included, or a setting) is a warning.
     *
     * @param list<Document> $documents
     *
     * @throws AccessDeniedException when the actor may not delete a document or its raw document
     */
    public function checkMany(Actor $actor, array $documents): CheckResult
    {
        $changes = [];
        $all = $this->withDerivedDocuments($documents);
        foreach ($all as $document) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::DELETE, $document);
            $changes[sprintf('documents/%s', $document->getId())] = ['from' => $document->getId(), 'to' => null];
        }
        $warnings = [];
        $ids = array_values(array_filter(array_map(fn (Document $document) => $document->getId(), $all)));
        $used = $this->documentRepository->findUsedIds($ids);
        foreach ($all as $document) {
            if (\in_array($document->getId(), $used, true)) {
                $warnings[] = $this->translator->trans('document.delete.still_used', ['%name%' => $document->getFilename()]);
            }
        }

        return new CheckResult(changes: $changes, warnings: $warnings);
    }

    /**
     * @param list<Document> $documents
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete a document or its raw document
     */
    public function deleteMany(Actor $actor, array $documents): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkMany($actor, $documents);

        $this->transactionRunner->run(function () use ($actor, $documents): void {
            $manager = $this->manager();
            $all = $this->withDerivedDocuments($documents);
            // Events and logs first: the log handler flushes, which must not run a pending DELETE and hide its error.
            foreach ($all as $document) {
                $this->eventDispatcher->dispatch(new DocumentDeletedEvent($document));
                $this->log($actor, $document);
            }
            foreach ($all as $document) {
                // Kept thumbnails lose their original, as the foreign key does: a later flush must not find it.
                foreach ($this->documentRepository->findThumbnailsIncludingPrivate($document) as $thumbnail) {
                    $thumbnail->setOriginal(null);
                }
                $manager->remove($document);
            }
            $manager->flush();
        });
    }

    /**
     * @param list<Document> $documents
     *
     * @return list<Document>
     */
    private function withDerivedDocuments(array $documents): array
    {
        $thumbnails = [];
        foreach ($documents as $document) {
            if ($document->isCustomFormAttachment()) {
                array_push($thumbnails, ...$this->documentRepository->findThumbnailsIncludingPrivate($document));
            }
        }
        $used = $this->documentRepository->findUsedIds(array_map(fn (Document $thumbnail) => (int) $thumbnail->getId(), $thumbnails));
        foreach ($thumbnails as $thumbnail) {
            // Kept without original, a private one would be readable without the right to read the answer, unless it is
            // attached to another answer itself.
            if (($thumbnail->isPrivate() && $thumbnail->getCustomFormFieldAttributes()->isEmpty()) || !\in_array($thumbnail->getId(), $used, true)) {
                $documents[] = $thumbnail;
            }
        }
        $all = [];
        foreach ($documents as $document) {
            $all[spl_object_id($document)] = $document;
            $raw = $document->getRawDocument();
            if ($raw instanceof Document) {
                $all[spl_object_id($raw)] = $raw;
            }
        }

        return array_values($all);
    }

    private function log(Actor $actor, Document $document): void
    {
        $this->logger->info($this->translator->trans('document.%name%.deleted', ['%name%' => (string) $document]), $actor->logContext($document));
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Document::class)
            ?? throw new \LogicException('No entity manager for documents.');
    }
}
