<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Events;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\Visibility;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use RZ\Roadiz\Documents\Exceptions\DocumentWithoutFileException;
use RZ\Roadiz\Documents\Models\DocumentInterface;

/**
 * Handle file management on document's lifecycle events, for projects using roadiz/documents without
 * Roadiz Core. Roadiz Core registers its own transactional document storage listener instead: never register both.
 */
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::preUpdate)]
final readonly class DocumentLifeCycleSubscriber
{
    public function __construct(private FilesystemOperator $documentsStorage)
    {
    }

    /**
     * @throws FilesystemException
     */
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $document = $args->getObject();

        if (!$document instanceof DocumentInterface) {
            return;
        }

        if (
            $args->hasChangedField('filename')
            && is_string($args->getOldValue('filename'))
            && is_string($args->getNewValue('filename'))
            && '' !== $args->getOldValue('filename')
        ) {
            // Filename also changes when the document file is replaced: only a real rename
            // (old file still stored) may throw, when it changes the file extension.
            $this->renameDocumentFilename($document, $args);
        }
        if (
            $args->hasChangedField('folder')
            && is_string($oldFolder = $args->getOldValue('folder'))
            && '' !== $oldFolder
        ) {
            // Replacing the file stores it in a new folder: delete the previous file.
            $this->deletePreviousFile($document, $args, $oldFolder);
        }
        if ($args->hasChangedField('private')) {
            if (true === $document->isPrivate()) {
                $this->makePrivate($document);
            } else {
                $this->makePublic($document);
            }
        }
    }

    private function renameDocumentFilename(DocumentInterface $document, PreUpdateEventArgs $args): void
    {
        $oldPath = $this->getDocumentMountPathForFilename($document, $args->getOldValue('filename'));
        $newPath = $this->getDocumentMountPathForFilename($document, $args->getNewValue('filename'));

        if ($oldPath === $newPath) {
            return;
        }

        if (!$this->documentsStorage->fileExists($oldPath)) {
            // Do not throw, just return
            return;
        }
        /*
         * Old file still exists: this is a rename, not a file replacement (DocumentFactory::updateDocument
         * deletes the old file first). A rename must not change how the stored file is served.
         */
        $newExtension = strtolower(pathinfo($args->getNewValue('filename'), PATHINFO_EXTENSION));
        if (strtolower(pathinfo($args->getOldValue('filename'), PATHINFO_EXTENSION)) !== $newExtension) {
            throw new DocumentTypeNotAllowedException($args->getNewValue('filename'), $newExtension);
        }
        if ($this->documentsStorage->fileExists($newPath)) {
            // Do not throw, just return
            return;
        }
        /*
         * Only perform IO rename if old file exists and new path is free.
         */
        $this->documentsStorage->move($oldPath, $newPath);
    }

    private function deletePreviousFile(DocumentInterface $document, PreUpdateEventArgs $args, string $oldFolder): void
    {
        $filename = $args->hasChangedField('filename') ? $args->getOldValue('filename') : $document->getFilename();
        $private = $args->hasChangedField('private') ? $args->getOldValue('private') : $document->isPrivate();
        if (!is_string($filename) || '' === $filename) {
            return;
        }
        $folderPath = (true === $private ? 'private://' : 'public://').$oldFolder;
        $path = $folderPath.DIRECTORY_SEPARATOR.$filename;

        try {
            if ($this->documentsStorage->fileExists($path)) {
                $this->documentsStorage->delete($path);
            }
            $this->cleanFileDirectory($folderPath);
        } catch (UnableToDeleteFile) {
            // Do not prevent the update when the previous file cannot be deleted.
        }
    }

    private function makePublic(DocumentInterface $document): void
    {
        $this->validateDocument($document);
        $documentPublicPath = $this->getDocumentPublicPath($document);
        $documentPrivatePath = $this->getDocumentPrivatePath($document);

        if ($this->documentsStorage->fileExists($documentPrivatePath)) {
            $this->documentsStorage->move(
                $documentPrivatePath,
                $documentPublicPath
            );
            $this->documentsStorage->setVisibility($documentPublicPath, Visibility::PUBLIC);
            $this->cleanFileDirectory($this->getDocumentPrivateFolderPath($document));
        }
    }

    private function makePrivate(DocumentInterface $document): void
    {
        $this->validateDocument($document);
        $documentPublicPath = $this->getDocumentPublicPath($document);
        $documentPrivatePath = $this->getDocumentPrivatePath($document);

        if ($this->documentsStorage->fileExists($documentPublicPath)) {
            $this->documentsStorage->move(
                $documentPublicPath,
                $documentPrivatePath
            );
            $this->documentsStorage->setVisibility($documentPrivatePath, Visibility::PRIVATE);
            $this->cleanFileDirectory($this->getDocumentPublicFolderPath($document));
        }
    }

    /**
     * Unlink file after document has been deleted.
     *
     * @throws FilesystemException
     */
    public function postRemove(PostRemoveEventArgs $args): void
    {
        $document = $args->getObject();

        if (!$document instanceof DocumentInterface) {
            return;
        }

        try {
            $this->validateDocument($document);
            $document->setRawDocument(null);
            $documentPath = $this->getDocumentPath($document);

            if ($this->documentsStorage->fileExists($documentPath)) {
                $this->documentsStorage->delete($documentPath);
            }
            $this->cleanFileDirectory($this->getDocumentFolderPath($document));
        } catch (UnableToDeleteFile|DocumentWithoutFileException) {
            // Do not prevent entity deletion when document does not have any file on system.
            // Do not prevent entity deletion when file cannot be deleted (permissions issue).
        }
    }

    /**
     * Remove document directory if there is no other file in it.
     *
     * @throws FilesystemException
     */
    private function cleanFileDirectory(string $documentFolderPath): void
    {
        if ($this->documentsStorage->directoryExists($documentFolderPath)) {
            $isDirEmpty = \count($this->documentsStorage->listContents($documentFolderPath)->toArray()) <= 0;
            if ($isDirEmpty) {
                $this->documentsStorage->deleteDirectory($documentFolderPath);
            }
        }
    }

    private function getDocumentRelativePathForFilename(DocumentInterface $document, string $filename): string
    {
        $this->validateDocument($document);

        return $document->getFolder().DIRECTORY_SEPARATOR.$filename;
    }

    private function getDocumentMountPathForFilename(DocumentInterface $document, string $filename): string
    {
        if ($document->isPrivate()) {
            return 'private://'.$this->getDocumentRelativePathForFilename($document, $filename);
        }

        return 'public://'.$this->getDocumentRelativePathForFilename($document, $filename);
    }

    private function getDocumentPath(DocumentInterface $document): string
    {
        $this->validateDocument($document);

        if ($document->isPrivate()) {
            return $this->getDocumentPrivatePath($document);
        }

        return $this->getDocumentPublicPath($document);
    }

    private function getDocumentPublicPath(DocumentInterface $document): string
    {
        return 'public://'.$document->getRelativePath();
    }

    private function getDocumentPrivatePath(DocumentInterface $document): string
    {
        return 'private://'.$document->getRelativePath();
    }

    private function getDocumentFolderPath(DocumentInterface $document): string
    {
        if ($document->isPrivate()) {
            return $this->getDocumentPrivateFolderPath($document);
        }

        return $this->getDocumentPublicFolderPath($document);
    }

    private function getDocumentPublicFolderPath(DocumentInterface $document): string
    {
        return 'public://'.$document->getFolder();
    }

    private function getDocumentPrivateFolderPath(DocumentInterface $document): string
    {
        return 'private://'.$document->getFolder();
    }

    /**
     * @throws DocumentWithoutFileException
     */
    private function validateDocument(DocumentInterface $document): void
    {
        if (!$document->isLocal()) {
            throw new DocumentWithoutFileException($document);
        }
    }
}
