<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\MessageHandler;

use Doctrine\Persistence\ManagerRegistry;
use Intervention\Image\Exception\NotReadableException;
use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\SizeableInterface;
use RZ\Roadiz\Documents\StoredImageReader;

final class DocumentSizeMessageHandler extends AbstractLockingDocumentMessageHandler
{
    private readonly StoredImageReader $imageReader;

    public function __construct(
        ImageManager $imageManager,
        ManagerRegistry $managerRegistry,
        LoggerInterface $messengerLogger,
        FilesystemOperator $documentsStorage,
        ?StoredImageReader $imageReader = null,
    ) {
        parent::__construct($managerRegistry, $messengerLogger, $documentsStorage);
        $this->imageReader = $imageReader ?? new StoredImageReader($imageManager, $documentsStorage);
    }

    protected function supports(DocumentInterface $document): bool
    {
        return $document->isLocal() && $document->isImage() && !$document->isSvg();
    }

    protected function processMessage(AbstractDocumentMessage $message, DocumentInterface $document): void
    {
        if (!$document instanceof SizeableInterface) {
            return;
        }
        try {
            [$width, $height] = $this->imageReader->readSize($document->getMountPath());
            $document->setImageWidth($width);
            $document->setImageHeight($height);
        } catch (NotReadableException $exception) {
            $this->messengerLogger->warning(
                'Document file is not a readable image.',
                [
                    'path' => $document->getMountPath(),
                    'message' => $exception->getMessage(),
                ]
            );
        }
    }
}
