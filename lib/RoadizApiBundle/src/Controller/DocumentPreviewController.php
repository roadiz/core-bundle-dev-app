<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /api/admin/documents/{id}/preview`: small WebP preview of a private image, for an `<img>`
 * that cannot send a bearer token. No authentication (PUBLIC_ACCESS on this exact path): the URL
 * carries a signature and an expiration (UriSigner), and is only issued by AdminDocumentNormalizer
 * in the resource of a document the actor may read. The image is re-encoded, never the file itself.
 *
 * Private images are never downscaled at upload: an image above MAX_PIXELS (or, with unknown
 * dimensions, a file above MAX_FILESIZE) is refused before decoding. The response is cached by
 * the browser only (`private`) until the signature expires, with an ETag on the file hash; no
 * server-side cache.
 */
#[AsController]
final readonly class DocumentPreviewController
{
    /** Largest image decoded for a preview, in pixels. */
    public const int MAX_PIXELS = 40_000_000;
    /** Largest file decoded for a preview when its dimensions are unknown, in bytes. */
    public const int MAX_FILESIZE = 10_000_000;

    public function __construct(
        private UriSigner $uriSigner,
        private AdminDocumentRepository $documentRepository,
        private FilesystemOperator $documentsStorage,
        private ImageManager $imageManager,
    ) {
    }

    public function __invoke(Request $request, int $id): Response
    {
        if (!$this->uriSigner->checkRequest($request)) {
            throw new AccessDeniedHttpException('Invalid or expired preview URL.');
        }
        $document = $this->documentRepository->findOneById($id);
        $mountPath = $document?->getMountPath();
        if (null === $document || null === $mountPath || !AdminDocumentNormalizer::hasPreview($document)) {
            throw new NotFoundHttpException('No preview for this document.');
        }

        $response = new Response();
        $response->setPrivate();
        // checkRequest() passed: `_expiration` is a signed timestamp in the future.
        $response->setMaxAge(max(0, min(AdminDocumentNormalizer::PREVIEW_TTL, $request->query->getInt('_expiration') - time())));
        if (null !== $document->getFileHash()) {
            $response->setEtag($document->getFileHash());
            if ($response->isNotModified($request)) {
                return $response;
            }
        }

        try {
            if (!$this->isDecodable($document, $mountPath)) {
                throw new NotFoundHttpException('No preview for this document.');
            }
            $image = $this->imageManager->read($this->documentsStorage->read($mountPath))
                ->scaleDown(AdminDocumentNormalizer::THUMBNAIL_SIZE, AdminDocumentNormalizer::THUMBNAIL_SIZE)
                ->toWebp(80);
        } catch (FilesystemException|\RuntimeException) {
            // Missing file, or a format the image driver cannot decode.
            throw new NotFoundHttpException('No preview for this document.');
        }

        $response->setContent((string) $image);
        $response->headers->set('Content-Type', 'image/webp');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * @throws FilesystemException
     */
    private function isDecodable(Document $document, string $mountPath): bool
    {
        if ($document->getImageWidth() > 0 && $document->getImageHeight() > 0) {
            return $document->getImageWidth() * $document->getImageHeight() <= self::MAX_PIXELS;
        }

        return ($document->getFilesize() ?? $this->documentsStorage->fileSize($mountPath)) <= self::MAX_FILESIZE;
    }
}
