<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\Documents\Events\DocumentDeletedEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Removes a document attached to custom form answers, with its thumbnails and raw original,
 * unless it is used elsewhere: by a node-source, a tag, an attribute, a setting
 * or a custom form answer that is not being deleted. Private thumbnails are removed
 * with it even when they are used, unless they are attached to such an answer.
 */
final readonly class CustomFormAttachmentRemover
{
    public function __construct(private EventDispatcherInterface $eventDispatcher)
    {
    }

    /**
     * @param \Closure(CustomFormFieldAttribute): bool $isAttributeDeleted whether an attribute is being deleted
     *
     * @return bool whether the document is removed
     */
    public function remove(Document $document, \Closure $isAttributeDeleted, EntityManagerInterface $entityManager): bool
    {
        if ($entityManager->getUnitOfWork()->isScheduledForDelete($document)) {
            return false;
        }
        /** @var DocumentRepository $repository */
        $repository = $entityManager->getRepository(Document::class);
        $settingIds = $repository->getAllDocumentsIdUsedInSettings();
        if ($this->isUsedElsewhere($document, $isAttributeDeleted, $settingIds)) {
            return false;
        }

        $this->removeThumbnails($document, $entityManager, $isAttributeDeleted);
        // Removed anyway with the document (cascade).
        $raw = $document->getRawDocument();
        if ($raw instanceof Document) {
            $this->delete($raw, $entityManager);
        }
        $this->delete($document, $entityManager);

        return true;
    }

    /**
     * Without original, thumbnails would lose their link with the answer, and its rights. Those used elsewhere are kept.
     *
     * @param (\Closure(CustomFormFieldAttribute): bool)|null $isAttributeDeleted whether an attribute is being deleted
     */
    public function removeThumbnails(Document $document, EntityManagerInterface $entityManager, ?\Closure $isAttributeDeleted = null): void
    {
        /** @var DocumentRepository $repository */
        $repository = $entityManager->getRepository(Document::class);
        $settingIds = $repository->getAllDocumentsIdUsedInSettings();
        foreach ($repository->findThumbnailsIncludingPrivate($document) as $thumbnail) {
            // Kept without original, a private one would be readable without the right to read the answer, unless it is
            // attached to another answer itself.
            if (($thumbnail->isPrivate() && $thumbnail->getCustomFormFieldAttributes()->isEmpty()) || !$this->isUsedElsewhere($thumbnail, $isAttributeDeleted ?? static fn (): bool => false, $settingIds)) {
                $this->delete($thumbnail, $entityManager);
            }
        }
    }

    /**
     * @param \Closure(CustomFormFieldAttribute): bool $isAttributeDeleted
     * @param array<int>                               $settingIds
     */
    private function isUsedElsewhere(Document $document, \Closure $isAttributeDeleted, array $settingIds): bool
    {
        if (
            !$document->getNodesSourcesByFields()->isEmpty()
            || !$document->getTagTranslations()->isEmpty()
            || !$document->getAttributeDocuments()->isEmpty()
            || \in_array($document->getId(), $settingIds, true)
        ) {
            return true;
        }

        return !$document->getCustomFormFieldAttributes()->forAll(
            fn (int|string $key, CustomFormFieldAttribute $attribute) => $isAttributeDeleted($attribute)
        );
    }

    private function delete(Document $document, EntityManagerInterface $entityManager): void
    {
        $this->eventDispatcher->dispatch(new DocumentDeletedEvent($document));
        $entityManager->remove($document);
    }
}
