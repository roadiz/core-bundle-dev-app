<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Console;

use Doctrine\Persistence\ManagerRegistry;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\SizeableInterface;
use RZ\Roadiz\Documents\StoredImageReader;
use RZ\Roadiz\Documents\SvgSizeResolver;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class DocumentSizeCommand extends AbstractDocumentCommand
{
    protected SymfonyStyle $io;
    private readonly StoredImageReader $imageReader;

    public function __construct(
        ManagerRegistry $managerRegistry,
        ImageManager $imageManager,
        FilesystemOperator $documentsStorage,
        ?string $name = null,
        ?StoredImageReader $imageReader = null,
    ) {
        parent::__construct($managerRegistry, $imageManager, $documentsStorage, $name);
        $this->imageReader = $imageReader ?? new StoredImageReader($imageManager, $documentsStorage);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->setName('documents:size')
            ->setDescription('Fetch every document size (width and height) and write it in database.')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);

        return $this->onEachDocument(function (DocumentInterface $document) {
            if ($document instanceof SizeableInterface) {
                $this->updateDocumentSize($document);
            }
        }, new SymfonyStyle($input, $output));
    }

    private function updateDocumentSize(DocumentInterface $document): void
    {
        if (!$document instanceof SizeableInterface) {
            return;
        }
        $mountPath = $document->getMountPath();
        if (null === $mountPath) {
            return;
        }
        if ($document->isSvg()) {
            try {
                $svgSizeResolver = new SvgSizeResolver($document, $this->documentsStorage);
                $document->setImageWidth($svgSizeResolver->getWidth());
                $document->setImageHeight($svgSizeResolver->getHeight());
            } catch (\RuntimeException $exception) {
                $this->io->error($mountPath.' is not a readable image: '.$exception->getMessage());
            }
        } elseif ($document->isImage()) {
            try {
                [$width, $height] = $this->imageReader->readSize($mountPath);
                $document->setImageWidth($width);
                $document->setImageHeight($height);
            } catch (DecoderException|FilesystemException) {
                /*
                 * Do nothing
                 * just return 0 width and height
                 */
                $this->io->error($document->getMountPath().' is not a readable image.');
            }
        }
    }
}
