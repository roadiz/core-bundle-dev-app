<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EntityHandler;

use Doctrine\Persistence\ObjectManager;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\Core\Handlers\AbstractHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * Handle operations with documents entities.
 */
final class DocumentHandler extends AbstractHandler
{
    private ?DocumentInterface $document = null;

    public function __construct(ObjectManager $objectManager, private readonly FilesystemOperator $documentStorage)
    {
        parent::__construct($objectManager);
    }

    /**
     * Get a Response object to force download document.
     * This method works for both private and public documents.
     *
     * @param bool $asAttachment
     * @return StreamedResponse
     * @throws FilesystemException
     */
    public function getDownloadResponse(bool $asAttachment = true): StreamedResponse
    {
        if ($this->document->isLocal()) {
            $documentPath = $this->document->getMountPath();

            if ($this->documentStorage->fileExists($documentPath)) {
                $mimeType = $this->documentStorage->mimeType($documentPath);
                $headers = [
                    "Content-Type" => $mimeType,
                    "Content-Length" => $this->documentStorage->fileSize($documentPath),
                    "X-Content-Type-Options" => "nosniff",
                ];
                // Only passive types may be rendered inline: anything able to run scripts
                // (HTML, SVG, XML…) is always downloaded, in a sandbox.
                if ($asAttachment || !self::isPassiveMimeType($mimeType)) {
                    $headers["Content-disposition"] = "attachment; filename=\"" . basename($this->document->getFilename()) . "\"";
                    $headers["Content-Security-Policy"] = "sandbox";
                }
                return new StreamedResponse(function () use ($documentPath) {
                    \fpassthru($this->documentStorage->readStream($documentPath));
                }, Response::HTTP_OK, $headers);
            }
        }

        throw new ResourceNotFoundException();
    }

    private static function isPassiveMimeType(string $mimeType): bool
    {
        $mimeType = strtolower(trim(explode(";", $mimeType)[0]));

        return "application/pdf" === $mimeType
            || "text/plain" === $mimeType
            || str_starts_with($mimeType, "audio/")
            || str_starts_with($mimeType, "video/")
            || (str_starts_with($mimeType, "image/") && !str_contains($mimeType, "svg") && !str_contains($mimeType, "xml"));
    }

    /**
     * Return documents folders with the same translation as
     * current document.
     *
     * @param Translation|null $translation
     * @return array
     */
    public function getFolders(Translation $translation = null): array
    {
        if (!$this->document instanceof Document) {
            return [];
        }
        /** @var FolderRepository $repository */
        $repository = $this->objectManager->getRepository(Folder::class);
        if (null !== $translation) {
            return $repository->findByDocumentAndTranslation($this->document, $translation);
        }

        $docTranslation = $this->document->getDocumentTranslations()->first();
        if ($docTranslation instanceof DocumentTranslation) {
            return $repository->findByDocumentAndTranslation($this->document, $docTranslation->getTranslation());
        }

        return $repository->findByDocumentAndTranslation($this->document);
    }

    public function getDocument(): ?DocumentInterface
    {
        return $this->document;
    }

    /**
     * @param DocumentInterface $document
     * @return $this
     */
    public function setDocument(DocumentInterface $document): self
    {
        $this->document = $document;
        return $this;
    }
}
