<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\EventSubscriber;

use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentAudioVideoMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentAverageColorMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentExifMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentFilesizeMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentPdfMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentRawMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSizeMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSvgMessage;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentFileUpdatedEvent;
use RZ\Roadiz\Documents\Events\FilterDocumentEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class DocumentMessageDispatchSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private MessageBusInterface $bus,
        private ?DeferredEffects $deferredEffects = null,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            // Only dispatch async message when document files are updated or created
            DocumentCreatedEvent::class => ['onFilterDocumentEvent', 0],
            DocumentFileUpdatedEvent::class => ['onFilterDocumentEvent', 0],
        ];
    }

    public function onFilterDocumentEvent(FilterDocumentEvent $event): void
    {
        $document = $event->getDocument();
        if (
            $document instanceof Document
            && \is_numeric($document->getId())
            && $document->isLocal()
        ) {
            $id = (int) $document->getId();
            // Custom form attachments never get derived documents (raw copy, thumbnails).
            $isAttachment = $document->isCustomFormAttachment();
            if (!$isAttachment) {
                $this->dispatch(new DocumentRawMessage($id));
            }
            $this->dispatch(new DocumentFilesizeMessage($id));
            $this->dispatch(new DocumentSizeMessage($id));
            $this->dispatch(new DocumentAverageColorMessage($id));
            $this->dispatch(new DocumentExifMessage($id));
            $this->dispatch(new DocumentSvgMessage($id));
            // Attachments are private: media metadata only, no thumbnail.
            $this->dispatch(new DocumentAudioVideoMessage($id));
            if (!$isAttachment) {
                $this->dispatch(new DocumentPdfMessage($id));
            }
        }
    }

    /**
     * Sent once the document is committed: the worker reads it from the database.
     */
    private function dispatch(AbstractDocumentMessage $message): void
    {
        $send = fn () => $this->bus->dispatch(new Envelope($message));
        if (null === $this->deferredEffects) {
            $send();

            return;
        }
        $this->deferredEffects->defer($send, $message::class.':'.$message->getDocumentId());
    }
}
