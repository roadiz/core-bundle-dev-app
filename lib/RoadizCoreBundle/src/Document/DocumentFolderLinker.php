<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Events\DocumentOutFolderEvent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Adds documents to folders and removes them, on behalf of an actor.
 *
 * Votes FolderVoter::ATTACH on each folder added or removed and DocumentVoter::EDIT on each document. Changes are
 * saved in one transaction; DocumentInFolderEvent and DocumentOutFolderEvent are dispatched after the flush, inside
 * the transaction, for the documents actually changed only.
 */
final readonly class DocumentFolderLinker
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<Document> $documents
     * @param list<Folder>   $folders
     *
     * @throws AccessDeniedException when the actor may not edit a document or attach to a folder
     */
    public function checkLink(Actor $actor, array $documents, array $folders): CheckResult
    {
        return $this->check($actor, $documents, $folders, $folders, []);
    }

    /**
     * @param list<Document> $documents
     * @param list<Folder>   $folders
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not edit a document or attach to a folder
     */
    public function link(Actor $actor, array $documents, array $folders): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkLink($actor, $documents, $folders);
        $this->apply($actor, array_map(fn (Document $document) => [$document, $folders, []], $documents));
    }

    /**
     * @param list<Document> $documents
     * @param list<Folder>   $folders
     *
     * @throws AccessDeniedException when the actor may not edit a document or attach to a folder
     */
    public function checkUnlink(Actor $actor, array $documents, array $folders): CheckResult
    {
        return $this->check($actor, $documents, $folders, [], $folders);
    }

    /**
     * @param list<Document> $documents
     * @param list<Folder>   $folders
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not edit a document or attach to a folder
     */
    public function unlink(Actor $actor, array $documents, array $folders): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkUnlink($actor, $documents, $folders);
        $this->apply($actor, array_map(fn (Document $document) => [$document, [], $folders], $documents));
    }

    /**
     * The document folders the actor cannot read are kept.
     *
     * @param list<Folder> $folders
     *
     * @throws AccessDeniedException when the actor may not edit the document or attach to an added or removed folder
     */
    public function checkSetFolders(Actor $actor, Document $document, array $folders): CheckResult
    {
        [$added, $removed] = $this->diffFolders($actor, $document, $folders);

        return $this->check($actor, [$document], [...$added, ...$removed], $added, $removed);
    }

    /**
     * @param list<Folder> $folders
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not edit the document or attach to an added or removed folder
     */
    public function setFolders(Actor $actor, Document $document, array $folders): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkSetFolders($actor, $document, $folders);
        [$added, $removed] = $this->diffFolders($actor, $document, $folders);
        $this->apply($actor, [[$document, $added, $removed]]);
    }

    /**
     * @param list<Document> $documents
     * @param list<Folder>   $voted
     * @param list<Folder>   $added
     * @param list<Folder>   $removed
     *
     * @throws AccessDeniedException
     */
    private function check(Actor $actor, array $documents, array $voted, array $added, array $removed): CheckResult
    {
        foreach ($voted as $folder) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::ATTACH, $folder);
        }
        $changes = [];
        foreach ($documents as $document) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::EDIT, $document);
            $from = self::folderIds($document->getFolders()->toArray());
            $to = array_values(array_diff(array_unique([...$from, ...self::folderIds($added)]), self::folderIds($removed)));
            sort($to);
            if ($from !== $to) {
                $changes[sprintf('documents/%s/folders', $document->getId())] = ['from' => $from, 'to' => $to];
            }
        }

        return new CheckResult(changes: $changes);
    }

    /**
     * @param list<array{Document, list<Folder>, list<Folder>}> $operations document, folders to add, folders to remove
     */
    private function apply(Actor $actor, array $operations): void
    {
        $this->transactionRunner->run(function () use ($actor, $operations): void {
            $events = [];
            $changed = [];
            foreach ($operations as [$document, $added, $removed]) {
                $id = spl_object_id($document);
                foreach ($added as $folder) {
                    if (!$document->getFolders()->contains($folder)) {
                        $document->addFolder($folder);
                        $events[$id.':in'] = new DocumentInFolderEvent($document);
                        $changed[$id] = $document;
                    }
                }
                foreach ($removed as $folder) {
                    if ($document->getFolders()->contains($folder)) {
                        $document->removeFolder($folder);
                        $events[$id.':out'] = new DocumentOutFolderEvent($document);
                        $changed[$id] = $document;
                    }
                }
            }
            if ([] === $changed) {
                return;
            }
            $this->managerRegistry->getManagerForClass(Folder::class)?->flush();
            foreach ($events as $event) {
                $this->eventDispatcher->dispatch($event);
            }
            foreach ($changed as $document) {
                $this->log($actor, $document);
            }
        });
    }

    /**
     * @param list<Folder> $folders
     *
     * @return array{list<Folder>, list<Folder>} folders to add, folders to remove
     */
    private function diffFolders(Actor $actor, Document $document, array $folders): array
    {
        $current = array_values(array_filter(
            $document->getFolders()->toArray(),
            fn (mixed $folder) => $folder instanceof Folder,
        ));
        $added = array_values(array_filter($folders, fn (Folder $folder) => !\in_array($folder, $current, true)));
        $removed = array_values(array_filter(
            $current,
            fn (Folder $folder) => !\in_array($folder, $folders, true)
                && $this->authorizationChecker->isGranted($actor, FolderVoter::READ, $folder),
        ));

        return [$added, $removed];
    }

    /**
     * @param array<mixed> $folders
     *
     * @return list<int>
     */
    private static function folderIds(array $folders): array
    {
        $ids = [];
        foreach ($folders as $folder) {
            if ($folder instanceof Folder && null !== $folder->getId()) {
                $ids[] = (int) $folder->getId();
            }
        }
        sort($ids);

        return $ids;
    }

    private function log(Actor $actor, Document $document): void
    {
        $context = ['entity' => $document];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info(
            $this->translator->trans('document.%name%.updated', ['%name%' => $document->getFilename()]),
            $context,
        );
    }
}
