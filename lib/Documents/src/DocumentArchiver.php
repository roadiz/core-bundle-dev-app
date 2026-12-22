<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Easily create and serve ZIP archives from your Roadiz documents.
 */
final readonly class DocumentArchiver
{
    public function __construct(private FilesystemOperator $documentsStorage)
    {
    }

    /**
     * @param iterable<DocumentInterface> $documents
     *
     * @return string path of a temporary file, unique and only readable by its owner: the caller deletes it
     *
     * @throws FilesystemException
     */
    public function archive(iterable $documents, string $name, bool $keepFolders = true): string
    {
        $filesystem = new Filesystem();
        $tmpFileName = $filesystem->tempnam(sys_get_temp_dir(), (new AsciiSlugger())->slug($name, '_').'_');

        try {
            $zip = new \ZipArchive();
            if (true !== $zip->open($tmpFileName, \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException('Unable to create the archive.');
            }

            /** @var DocumentInterface $document */
            foreach ($documents as $document) {
                if (null !== $rawDocument = $document->getRawDocument()) {
                    $document = $rawDocument;
                }
                if ($document->isLocal()) {
                    $mountPath = $document->getMountPath();
                    if (null !== $mountPath && $this->documentsStorage->fileExists($mountPath)) {
                        if ($keepFolders) {
                            $zipPathname = $document->getFolder().DIRECTORY_SEPARATOR.$document->getFilename();
                        } else {
                            $zipPathname = $document->getFilename();
                        }
                        $zip->addFromString($zipPathname, $this->documentsStorage->read($mountPath));
                    }
                }
            }
            if (!$zip->close()) {
                throw new \RuntimeException('Unable to write the archive.');
            }
        } catch (\Throwable $exception) {
            $filesystem->remove($tmpFileName);
            throw $exception;
        }

        return $tmpFileName;
    }

    /**
     * @param iterable<DocumentInterface> $documents
     *
     * @throws FilesystemException
     */
    public function archiveAndServe(
        iterable $documents,
        string $name,
        bool $keepFolders = true,
        bool $unlink = true,
    ): BinaryFileResponse {
        $filename = $this->archive($documents, $name, $keepFolders);
        $response = new BinaryFileResponse(
            $filename,
            Response::HTTP_OK,
            ['Content-Type' => 'application/zip'],
            false,
        );
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            (new AsciiSlugger())->slug($name.' '.date('YmdHis'), '_').'.zip',
        );
        $response->deleteFileAfterSend($unlink);

        return $response;
    }
}
