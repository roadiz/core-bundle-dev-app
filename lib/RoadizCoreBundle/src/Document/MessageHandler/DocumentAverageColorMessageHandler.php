<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\MessageHandler;

use Doctrine\Persistence\ManagerRegistry;
use Intervention\Image\Exceptions\RuntimeException as ImageException;
use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentAverageColorMessage;
use RZ\Roadiz\Documents\AverageColorResolver;
use RZ\Roadiz\Documents\Models\AdvancedDocumentInterface;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\StoredImageReader;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: DocumentAverageColorMessage::class)]
final class DocumentAverageColorMessageHandler extends AbstractLockingDocumentMessageHandler
{
    private readonly StoredImageReader $imageReader;

    public function __construct(
        ImageManager $imageManager,
        LockFactory $lockFactory,
        ManagerRegistry $managerRegistry,
        LoggerInterface $messengerLogger,
        FilesystemOperator $documentsStorage,
        ?StoredImageReader $imageReader = null,
    ) {
        parent::__construct($lockFactory, $managerRegistry, $messengerLogger, $documentsStorage);
        $this->imageReader = $imageReader ?? new StoredImageReader($imageManager, $documentsStorage);
    }

    #[\Override]
    protected function supports(DocumentInterface $document): bool
    {
        return $document->isLocal() && $document->isProcessable();
    }

    #[\Override]
    protected function processMessage(AbstractDocumentMessage $message, DocumentInterface $document): void
    {
        $mountPath = $document->getMountPath();

        if (null === $mountPath) {
            return;
        }

        if (!$document instanceof AdvancedDocumentInterface) {
            return;
        }
        try {
            $mediumColor = (new AverageColorResolver())->getAverageColor($this->imageReader->read($mountPath));
            $document->setImageAverageColor($mediumColor);
        } catch (ImageException|FilesystemException $exception) {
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
