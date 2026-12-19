<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\MessageHandler;

use Doctrine\Persistence\ManagerRegistry;
use Intervention\Image\Exceptions\RuntimeException as ImageException;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\ImageSizeReader;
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
        private readonly ImageSizeReader $imageSizeReader,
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
        return $document->isLocal() && $document->isImage() && !$document->isSvg();
    }

    #[\Override]
    protected function processMessage(AbstractDocumentMessage $message, DocumentInterface $document): void
    {
        $mountPath = $document->getMountPath();

        if (null === $mountPath) {
            return;
        }

        if (!$document instanceof SizeableInterface) {
            return;
        }

        // An embed keeps the media size given by its platform: its file is only the thumbnail.
        if ($document->isEmbed() && $document->getImageWidth() > 0 && $document->getImageHeight() > 0) {
            return;
        }

        // Always computed otherwise, even over an existing size: the size read from a replaced file header is provisional.
        try {
            [$width, $height] = $this->imageSizeReader->read($this->documentsStorage->readStream($mountPath));
            $document->setImageWidth($width);
            $document->setImageHeight($height);
        } catch (ImageException|FilesystemException $exception) {
            $this->messengerLogger->warning(
                'Document file is not a readable image.',
                [
                    'path' => $mountPath,
                    'message' => $exception->getMessage(),
                ]
            );
        }
    }
}
