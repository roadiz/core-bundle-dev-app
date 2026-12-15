<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\MediaFinder\SoundcloudEmbedFinder;
use RZ\Roadiz\CoreBundle\Document\MediaFinder\YoutubeEmbedFinder;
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
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Exceptions\APINeedsAuthentificationException;
use RZ\Roadiz\Documents\MediaFinders\AbstractEmbedFinder;
use RZ\Roadiz\Documents\MediaFinders\EmbedFinderFactory;
use RZ\Roadiz\Documents\MediaFinders\EmbedFinderInterface;
use RZ\Roadiz\Documents\MediaFinders\RandomImageFinder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates documents from external media (embed URL, random image) on behalf of an actor.
 *
 * Votes ROLE_ACCESS_DOCUMENTS, and FolderVoter::ATTACH on the target folder. A media already imported is reused
 * when the actor may read it (and edit it, to add it to a folder). The media feed and thumbnail are downloaded
 * inside the transaction. Created documents dispatch DocumentCreatedEvent; reused ones DocumentInFolderEvent when
 * they were added to the folder; both after the flush, inside the transaction. Stored thumbnails are deleted if the
 * transaction rolls back.
 */
final readonly class DocumentEmbedder
{
    public function __construct(
        private EmbedFinderFactory $embedFinderFactory,
        private RandomImageFinder $randomImageFinder,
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
        #[Autowire(param: 'roadiz_core.medias.google_server_id')]
        private ?string $googleServerId = null,
        #[Autowire(param: 'roadiz_core.medias.soundcloud_client_id')]
        private ?string $soundcloudClientId = null,
    ) {
    }

    /**
     * Resolves the media platform without any network call.
     *
     * @throws AccessDeniedException when the actor may not create documents, attach them to $folder, or reuse the
     *                               existing media
     */
    public function check(Actor $actor, string $url, ?Folder $folder = null): CheckResult
    {
        $this->denyUnlessCanCreate($actor, $folder);
        $violations = new ConstraintViolationList();
        try {
            $finder = $this->embedFinderFactory->createForUrl($url);
        } catch (\InvalidArgumentException) {
            $violations->add(new ConstraintViolation($this->translator->trans('This value is not a valid URL.', [], 'validators'), 'This value is not a valid URL.', [], $url, 'url', $url));

            return new CheckResult($violations);
        }
        if (null === $finder) {
            $violations->add(new ConstraintViolation($this->translator->trans('No media platform supports this URL.', [], 'validators'), 'No media platform supports this URL.', [], $url, 'url', $url));

            return new CheckResult($violations);
        }

        // Same lookup as AbstractEmbedFinder::createDocumentFromFeed() before any download.
        $embedId = $finder instanceof AbstractEmbedFinder ? $finder->getEmbedId() : $url;
        $existing = $this->documentRepository->findOneByEmbed($embedId, $finder::getPlatform());
        if (null === $existing) {
            return new CheckResult($violations, ['documents/new' => ['from' => null, 'to' => $finder::getPlatform().':'.$embedId]]);
        }
        $this->denyUnlessCanReuse($actor, $existing);
        $changes = [];
        if (null !== $folder && !$existing->getFolders()->contains($folder)) {
            $changes[sprintf('documents/%s/folders/%s', $existing->getId(), $folder->getId())] = ['from' => null, 'to' => $folder->getId()];
        }

        return new CheckResult($violations, $changes, [
            $this->translator->trans('document.embed.media_reused', ['%name%' => $existing->getFilename()]),
        ]);
    }

    /**
     * @return list<Document> a podcast URL may create one document per episode
     *
     * @throws ReadOnlyActorException            when the actor is read-only
     * @throws AccessDeniedException             when the actor may not create documents, attach them to $folder, or
     *                                           reuse the existing media
     * @throws ValidationFailedException         when no media platform supports the URL
     * @throws APINeedsAuthentificationException
     * @throws ExceptionInterface                when the media feed cannot be downloaded
     * @throws FilesystemException
     */
    public function embed(Actor $actor, string $url, ?Folder $folder = null): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $url, $folder)->throwIfInvalid($url);
        $finder = $this->embedFinderFactory->createForUrl($url)
            ?? throw new \LogicException('No media platform supports this URL.');
        if ($finder instanceof YoutubeEmbedFinder) {
            $finder->setKey($this->googleServerId);
        }
        if ($finder instanceof SoundcloudEmbedFinder) {
            $finder->setKey($this->soundcloudClientId);
        }

        return $this->createFrom($actor, $finder, $folder);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not create documents or attach them to $folder
     * @throws \RuntimeException      when no random image was found
     * @throws ExceptionInterface     when the image cannot be downloaded
     * @throws FilesystemException
     */
    public function random(Actor $actor, ?Folder $folder = null): Document
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->denyUnlessCanCreate($actor, $folder);
        if (!$this->randomImageFinder instanceof EmbedFinderInterface) {
            throw new \RuntimeException('Random image finder must be instance of '.EmbedFinderInterface::class);
        }

        return $this->createFrom($actor, $this->randomImageFinder, $folder)[0]
            ?? throw new \RuntimeException('document.random_not_found');
    }

    /**
     * @return list<Document>
     */
    private function createFrom(Actor $actor, EmbedFinderInterface $finder, ?Folder $folder): array
    {
        return $this->transactionRunner->run(function () use ($actor, $finder, $folder): array {
            $result = $finder->createDocumentFromFeed($this->manager(), $this->documentFactory);
            $documents = array_values(array_filter(\is_array($result) ? $result : [$result], fn (mixed $document) => $document instanceof Document));
            $created = [];
            $addedToFolder = [];
            foreach ($documents as $document) {
                if (null === $document->getId()) {
                    $created[] = $document;
                    $path = $document->getMountPath();
                    if (null !== $path) {
                        // A new document file is always stored in a new folder.
                        $this->deferredEffects->onRollback(fn () => $this->documentsStorage->deleteDirectory(\dirname($path)));
                    }
                } else {
                    $this->denyUnlessCanReuse($actor, $document);
                }
                if (null !== $folder && !$document->getFolders()->contains($folder)) {
                    $document->addFolder($folder);
                    if (null !== $document->getId()) {
                        $addedToFolder[] = $document;
                    }
                }
            }
            $this->manager()->flush();
            foreach ($created as $document) {
                $this->eventDispatcher->dispatch(new DocumentCreatedEvent($document));
                $this->log($actor, 'document.%name%.uploaded', $document);
            }
            foreach ($addedToFolder as $document) {
                $this->eventDispatcher->dispatch(new DocumentInFolderEvent($document));
                $this->log($actor, 'document.%name%.updated', $document);
            }

            return $documents;
        });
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

    /**
     * @throws AccessDeniedException
     */
    private function denyUnlessCanReuse(Actor $actor, Document $document): void
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::READ, $document);
        // Importing a feed again overwrites the reused document's metadata: it must be editable, folder or not.
        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::EDIT, $document);
    }

    private function log(Actor $actor, string $message, Document $document): void
    {
        $context = ['entity' => $document];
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
