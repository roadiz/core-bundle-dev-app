<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\MessageHandler;

use Doctrine\Persistence\ManagerRegistry;
use Intervention\Image\Exception\NotReadableException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\Documents\DownscaleImageManager;
use RZ\Roadiz\Documents\Models\DocumentInterface;

final class DocumentRawMessageHandler extends AbstractLockingDocumentMessageHandler
{
    public function __construct(
        private readonly DownscaleImageManager $downscaleImageManager,
        ManagerRegistry $managerRegistry,
        LoggerInterface $logger,
        FilesystemOperator $documentsStorage
    ) {
        parent::__construct($managerRegistry, $logger, $documentsStorage);
    }

    /**
     * @param  DocumentInterface $document
     * @return bool
     */
    protected function supports(DocumentInterface $document): bool
    {
        return $document->isLocal() && null !== $document->getRelativePath() && $document->isProcessable();
    }

    protected function processMessage(AbstractDocumentMessage $message, DocumentInterface $document): void
    {
        try {
            $this->downscaleImageManager->processAndOverrideDocument($document);
        } catch (NotReadableException $exception) {
            // Handling the message again would fail the same way.
            $this->messengerLogger->warning('Document file is not a readable image.', [
                'path' => $document->getMountPath(),
                'message' => $exception->getMessage()
            ]);
        }
    }
}
