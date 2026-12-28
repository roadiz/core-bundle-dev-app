<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Document;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\Documents\Models\BaseDocumentInterface;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Builds AdminDocument resources and document references. A document is readable with
 * DocumentVoter::READ, and READ_PRIVATE when it is private (custom form answer attachments
 * also need CustomFormAnswerVoter::READ, voted by DocumentVoter). A reference to an unreadable
 * document is opaque (`label: null, accessible: false`).
 *
 * The thumbnail URL of a private document is a short-lived signed URL of
 * DocumentPreviewController: it is only issued in the resource of a readable document.
 */
final readonly class AdminDocumentNormalizer
{
    /** Bounding box of thumbnails and previews, in pixels. */
    public const int THUMBNAIL_SIZE = 320;
    /** Lifetime of a signed preview URL, in seconds. */
    public const int PREVIEW_TTL = 600;
    public const string PREVIEW_ROUTE = 'roadiz_api_admin_document_preview';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private FilesystemOperator $documentsStorage,
        private UrlHelper $urlHelper,
        private DocumentUrlGeneratorInterface $documentUrlGenerator,
        private UrlGeneratorInterface $urlGenerator,
        private UriSigner $uriSigner,
    ) {
    }

    /**
     * Whether DocumentPreviewController renders a preview of this private document: a raster
     * image with a file (an SVG is never rendered).
     */
    public static function hasPreview(Document $document): bool
    {
        return $document->isPrivate() && $document->isImage() && !$document->isSvg() && $document->isLocal();
    }

    public function canRead(Document $document): bool
    {
        return $this->authorizationChecker->isGranted(DocumentVoter::READ, $document)
            && (!$document->isPrivate() || $this->authorizationChecker->isGranted(DocumentVoter::READ_PRIVATE, $document));
    }

    /**
     * @param string|null $locale label translation (default: the default translation)
     *
     * @return array{id: int|null, label: string|null, labelLocale: string|null, accessible: bool}
     */
    public function reference(Document $document, ?string $locale = null): array
    {
        return $this->canRead($document)
            ? ['id' => $document->getId(), 'label' => $this->label($document, $locale), 'labelLocale' => $this->labelLocale($document, $locale), 'accessible' => true]
            : ['id' => $document->getId(), 'label' => null, 'labelLocale' => null, 'accessible' => false];
    }

    /**
     * Document name in the given translation (default: the default translation), else its file
     * name, else its embed id.
     */
    public function label(Document $document, ?string $locale = null): string
    {
        return $this->namedTranslation($document, $locale)?->getName()
            ?? ('' !== $document->getFilename() ? $document->getFilename() : (string) $document->getEmbedId());
    }

    /**
     * Locale of label(), null when it is the file name or the embed id.
     */
    public function labelLocale(Document $document, ?string $locale = null): ?string
    {
        return $this->namedTranslation($document, $locale)?->getTranslation()->getLocale();
    }

    private function namedTranslation(Document $document, ?string $locale): ?DocumentTranslation
    {
        foreach ($document->getDocumentTranslations() as $translation) {
            if (
                $translation instanceof DocumentTranslation
                && (null === $locale ? $translation->getTranslation()->isDefaultTranslation() : $translation->getTranslation()->getLocale() === $locale)
                && null !== $translation->getName() && '' !== $translation->getName()
            ) {
                return $translation;
            }
        }

        return null;
    }

    /**
     * The document must be readable (see canRead()).
     *
     * @param list<string>|null $locales locales of the translations to keep, null for all of them
     */
    public function toResource(Document $document, ?array $locales = null): AdminDocument
    {
        $translations = array_filter(
            $document->getDocumentTranslations()->toArray(),
            fn (DocumentTranslation $translation) => null === $locales || \in_array($translation->getTranslation()->getLocale(), $locales, true),
        );
        usort($translations, fn (DocumentTranslation $a, DocumentTranslation $b) => [!$a->getTranslation()->isDefaultTranslation(), $a->getTranslation()->getId()]
            <=> [!$b->getTranslation()->isDefaultTranslation(), $b->getTranslation()->getId()]);
        $original = $document->getOriginal();

        return new AdminDocument(
            $document,
            $document->getId() ?? throw new \LogicException('Only persisted documents are exposed.'),
            $document->getFilename(),
            $document->getMimeType(),
            $document->getShortType(),
            $document->isPrivate(),
            $document->getEmbedId(),
            $document->getEmbedPlatform(),
            $document->getImageWidth(),
            $document->getImageHeight(),
            $document->getMediaDuration(),
            $document->getImageAverageColor(),
            $document->getFilesize(),
            $document->getHotspot(),
            $document->getImageCropAlignment(),
            $document->getCopyrightValidSince(),
            $document->getCopyrightValidUntil(),
            $this->publicUrl($document),
            $this->thumbnailUrl($document),
            $original instanceof Document && $this->canRead($original) ? $original->getId() : null,
            array_values(array_map(
                fn (Folder $folder) => ['id' => $folder->getId(), 'label' => AdminFolder::nameOf($folder), 'labelLocale' => AdminFolder::nameLocaleOf($folder)],
                array_filter($document->getFolders()->toArray(), fn (mixed $folder) => $folder instanceof Folder && $this->authorizationChecker->isGranted(FolderVoter::READ, $folder)),
            )),
            array_map(fn (DocumentTranslation $translation) => [
                'id' => (int) $translation->getId(),
                'locale' => $translation->getTranslation()->getLocale(),
                'name' => $translation->getName(),
                'description' => $translation->getDescription(),
                'copyright' => $translation->getCopyright(),
                'externalUrl' => $translation->getExternalUrl(),
            ], $translations),
            $document->getCreatedAt(),
            $document->getUpdatedAt(),
        );
    }

    /**
     * Absolute URL of a small image of the document (see THUMBNAIL_SIZE): its own processed
     * image when public, else its first public thumbnail (video, PDF…), else a signed preview URL
     * when it is a private image, else null.
     */
    private function thumbnailUrl(Document $document): ?string
    {
        if (!$document->isPrivate() && $document->isImage() && $document->isLocal()) {
            return $this->processedUrl($document);
        }
        // Public thumbnails only.
        foreach ($document->getThumbnails() as $thumbnail) {
            if ($thumbnail->isImage() && $thumbnail->isLocal()) {
                return $this->processedUrl($thumbnail);
            }
        }
        if (!self::hasPreview($document)) {
            return null;
        }

        return $this->uriSigner->sign(
            $this->urlGenerator->generate(self::PREVIEW_ROUTE, ['id' => $document->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
            new \DateInterval('PT'.self::PREVIEW_TTL.'S'),
        );
    }

    private function processedUrl(BaseDocumentInterface $document): string
    {
        return $this->documentUrlGenerator
            ->setDocument($document)
            ->setOptions(['width' => self::THUMBNAIL_SIZE, 'height' => self::THUMBNAIL_SIZE, 'quality' => 80])
            ->getUrl(true);
    }

    /**
     * Absolute public URL of the original file; never for a private document.
     */
    private function publicUrl(BaseDocumentInterface $document): ?string
    {
        $mountPath = $document->getMountPath();
        if ($document->isPrivate() || null === $mountPath) {
            return null;
        }
        try {
            return $this->urlHelper->getAbsoluteUrl($this->documentsStorage->publicUrl($mountPath));
        } catch (FilesystemException) {
            // Storage without public URL.
            return null;
        }
    }
}
