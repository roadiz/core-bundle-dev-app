<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Visibility;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use RZ\Roadiz\Documents\Models\DocumentInterface;

/**
 * Keeps the stored file of a document where its database row says it is, without ever losing it.
 *
 * When a flush changes where a document file lives (rename, privacy change, replaced file in a new folder),
 * the file is copied to its new location during the flush, and its previous location is deleted only once the
 * change is committed (DeferredEffects). A removed document file is deleted once the removal is committed. When
 * the transaction rolls back, the new copy is deleted and the previous file is left untouched.
 *
 * A document made private is the exception: its public file is deleted during the flush, and restored from the
 * private copy when the transaction rolls back.
 */
#[AsDoctrineListener(event: Events::preUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
final readonly class DocumentStorageSubscriber
{
    public function __construct(
        private FilesystemOperator $documentsStorage,
        private DeferredEffects $deferredEffects,
    ) {
    }

    /**
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException when a rename changes the file extension
     */
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $document = $args->getObject();
        if (!$document instanceof DocumentInterface || !$document->isLocal()) {
            return;
        }

        $oldFilename = self::oldValue($args, 'filename', $document->getFilename());
        $oldFolder = self::oldValue($args, 'folder', $document->getFolder());
        $oldPrivate = (bool) self::oldValue($args, 'private', $document->isPrivate());
        if (!\is_string($oldFilename) || '' === $oldFilename || !\is_string($oldFolder) || '' === $oldFolder) {
            return;
        }

        $oldPath = self::mountPath($oldPrivate, $oldFolder, $oldFilename);
        $newPath = self::mountPath($document->isPrivate(), $document->getFolder(), $document->getFilename());
        if ($oldPath === $newPath || !$this->documentsStorage->fileExists($oldPath)) {
            return;
        }

        $replaced = $oldFolder !== $document->getFolder();
        if (!$replaced && $oldFilename !== $document->getFilename()) {
            // A rename must not change how the stored file is served.
            $newExtension = strtolower(pathinfo($document->getFilename(), PATHINFO_EXTENSION));
            if (strtolower(pathinfo($oldFilename, PATHINFO_EXTENSION)) !== $newExtension) {
                throw new DocumentTypeNotAllowedException($document->getFilename(), $newExtension);
            }
        }

        $privacyChanged = $oldPrivate !== $document->isPrivate();
        $visibility = $privacyChanged ? ($document->isPrivate() ? Visibility::PRIVATE : Visibility::PUBLIC) : null;
        if ($replaced) {
            // The replacing file was written for this change: the previous file is never copied to the new folder.
            if ($this->documentsStorage->fileExists($newPath)) {
                $this->deferredEffects->onRollback(fn () => $this->delete($newPath));
            } elseif (!$this->moveWrittenFile($document, $newPath)) {
                // No replacing file: leave the previous one where it is.
                return;
            }
        } elseif (!$this->documentsStorage->fileExists($newPath)) {
            $this->copy($oldPath, $newPath, $visibility);
            // The new file is not referenced once the change is rolled back.
            $this->deferredEffects->onRollback(fn () => $this->delete($newPath));
        } elseif ($privacyChanged) {
            // A copy left by an earlier privacy change, possibly outdated: overwrite it.
            $this->documentsStorage->delete($newPath);
            $this->copy($oldPath, $newPath, $visibility);
        } else {
            // Another file already has this name: leave both files where they are.
            return;
        }

        if ($privacyChanged && $document->isPrivate()) {
            $this->unpublish($oldPath, self::mountPath(true, $oldFolder, $oldFilename), $newPath);

            return;
        }
        $this->deferredEffects->defer(fn () => $this->delete($oldPath, $document), 'document-file:'.$oldPath);
    }

    /**
     * The replacing file may have been written before the privacy changed, under the other visibility: it is
     * moved during the flush, so that a private document never leaves it publicly served.
     *
     * @return bool whether a replacing file was found
     *
     * @throws FilesystemException
     */
    private function moveWrittenFile(DocumentInterface $document, string $newPath): bool
    {
        $writtenPath = self::mountPath(!$document->isPrivate(), $document->getFolder(), $document->getFilename());
        if (!$this->documentsStorage->fileExists($writtenPath)) {
            return false;
        }
        $this->copy($writtenPath, $newPath, $document->isPrivate() ? Visibility::PRIVATE : Visibility::PUBLIC);
        $this->deferredEffects->onRollback(fn () => $this->delete($newPath));
        $this->delete($writtenPath);

        return true;
    }

    /**
     * A private document must never stay publicly served: its public file is deleted during the flush, so that
     * a failure fails the flush, and restored from a private copy if the change is rolled back.
     *
     * @throws FilesystemException
     */
    private function unpublish(string $publicPath, string $backupPath, string $newPath): void
    {
        if ($backupPath !== $newPath) {
            // The file was replaced too: keep the previous one privately until the change is committed.
            if ($this->documentsStorage->fileExists($backupPath)) {
                $this->documentsStorage->delete($backupPath);
            }
            $this->copy($publicPath, $backupPath, Visibility::PRIVATE);
            $this->deferredEffects->onRollback(fn () => $this->delete($backupPath));
            $this->deferredEffects->defer(fn () => $this->delete($backupPath), 'document-file:'.$backupPath);
        }
        $this->deferredEffects->onRollback(fn () => $this->copy($backupPath, $publicPath, Visibility::PUBLIC));
        $this->delete($publicPath);
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $document = $args->getObject();
        if (!$document instanceof DocumentInterface || !$document->isLocal()) {
            return;
        }
        $document->setRawDocument(null);
        $path = self::mountPath($document->isPrivate(), $document->getFolder(), $document->getFilename());
        $this->deferredEffects->defer(fn () => $this->delete($path), 'document-file:'.$path);
    }

    /**
     * Deletes a file and its folder once empty, unless the document still points at it (its location changed
     * back in a later flush).
     *
     * @throws FilesystemException
     */
    private function delete(string $path, ?DocumentInterface $document = null): void
    {
        if (null !== $document && $document->getMountPath() === $path) {
            return;
        }
        if ($this->documentsStorage->fileExists($path)) {
            $this->documentsStorage->delete($path);
        }
        $folder = \dirname($path);
        if (
            $this->documentsStorage->directoryExists($folder)
            && 0 === \count($this->documentsStorage->listContents($folder)->toArray())
        ) {
            $this->documentsStorage->deleteDirectory($folder);
        }
    }

    /**
     * @throws FilesystemException
     */
    private function copy(string $from, string $to, ?string $visibility): void
    {
        $this->documentsStorage->copy($from, $to);
        if (null !== $visibility) {
            $this->documentsStorage->setVisibility($to, $visibility);
        }
    }

    private static function oldValue(PreUpdateEventArgs $args, string $field, mixed $current): mixed
    {
        return $args->hasChangedField($field) ? $args->getOldValue($field) : $current;
    }

    private static function mountPath(bool $private, string $folder, string $filename): string
    {
        return ($private ? 'private://' : 'public://').$folder.'/'.$filename;
    }
}
