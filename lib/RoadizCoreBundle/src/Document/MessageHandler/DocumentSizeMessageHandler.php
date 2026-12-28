<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\MessageHandler;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\DocumentSizeReader;
use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSizeMessage;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\SizeableInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: DocumentSizeMessage::class)]
final class DocumentSizeMessageHandler extends AbstractLockingDocumentMessageHandler
{
    public function __construct(
        private readonly DocumentSizeReader $documentSizeReader,
        LockFactory $lockFactory,
        ManagerRegistry $managerRegistry,
        LoggerInterface $messengerLogger,
        FilesystemOperator $documentsStorage,
    ) {
        parent::__construct($lockFactory, $managerRegistry, $messengerLogger, $documentsStorage);
    }

    #[\Override]
    protected function supports(DocumentInterface $document): bool
    {
        return $this->documentSizeReader->supports($document);
    }

    #[\Override]
    protected function processMessage(AbstractDocumentMessage $message, DocumentInterface $document): void
    {
        // An embed keeps the media size given by its platform: its file is only the thumbnail.
        if ($document->isEmbed() && $document instanceof SizeableInterface && $document->getImageWidth() > 0 && $document->getImageHeight() > 0) {
            return;
        }
        // Always decoded otherwise, even with a size: the size read from the header on replacement is provisional.
        $this->documentSizeReader->read($document);
    }
}
