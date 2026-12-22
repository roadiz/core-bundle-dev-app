<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocumentDownloadInput;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Downloads document files from the documents storage, never from a path of the request:
 *
 * - `GET /api/admin/documents/{id}/download`: the file of a readable document (DocumentProvider, 404 otherwise),
 *   DocumentVoter::DOWNLOAD voted by the operation, streamed;
 * - `POST /api/admin/documents/download` `{ids}`: a zip archive of the files. Every document must be readable (404
 *   naming the first one that is not), granted DOWNLOAD (403) and have a stored file (422): an archive is never
 *   silently partial. At most `roadiz_api.admin.download_max_documents` documents and
 *   `roadiz_api.admin.download_max_size` bytes (422).
 *
 * The original file is served: the raw copy of a downscaled image when it has one (as the back-office archive), else
 * the file of the document. Each download of a private
 * document is logged. Files are sent as attachments (`nosniff`, `sandbox`), and never cached
 * (AdminResponseHeadersListener).
 *
 * @implements ProcessorInterface<AdminDocument|AdminDocumentDownloadInput, Response>
 *
 * @internal
 */
final readonly class DocumentDownloadProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminDocumentRepository $documentRepository,
        private AdminDocumentNormalizer $normalizer,
        private ActorAuthorizationChecker $authorizationChecker,
        private FilesystemOperator $documentsStorage,
        private LoggerInterface $logger,
        #[Autowire(param: 'roadiz_api.admin.download_max_documents')]
        private int $maxDocuments,
        #[Autowire(param: 'roadiz_api.admin.download_max_size')]
        private int $maxSize,
    ) {
    }

    /**
     * @throws FilesystemException
     */
    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        if ($data instanceof AdminDocument) {
            return $this->download($data->getEntity());
        }
        if (!$data instanceof AdminDocumentDownloadInput) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminDocument::class, AdminDocumentDownloadInput::class));
        }

        return $this->archive(array_values(array_unique($data->ids)));
    }

    /**
     * @throws FilesystemException
     */
    private function download(Document $document): StreamedResponse
    {
        $file = self::original($document);
        $path = $file->getMountPath();
        if (null === $path || !$this->documentsStorage->fileExists($path)) {
            throw new NotFoundHttpException('The document has no file.');
        }
        $this->logPrivate($document);
        $filename = self::filename($file->getFilename());

        return new StreamedResponse(function () use ($path): void {
            $stream = $this->documentsStorage->readStream($path);
            fpassthru($stream);
            fclose($stream);
        }, Response::HTTP_OK, [
            'Content-Type' => $file->getMimeType(),
            'Content-Length' => (string) $this->documentsStorage->fileSize($path),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, self::fallback($filename)),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    /**
     * @param list<int> $ids
     *
     * @throws FilesystemException
     */
    private function archive(array $ids): BinaryFileResponse
    {
        if (\count($ids) > $this->maxDocuments) {
            throw new UnprocessableEntityHttpException(\sprintf('%d documents are requested, more than the maximum of %d per archive.', \count($ids), $this->maxDocuments));
        }
        $actor = $this->adminAuthentication->getActor();
        $documents = [];
        foreach ($this->documentRepository->findByIds($ids) as $document) {
            $documents[(int) $document->getId()] = $document;
        }
        // Votes every document before reading any file.
        $paths = [];
        $names = [];
        $size = 0;
        foreach ($ids as $id) {
            $document = $documents[$id] ?? null;
            if (null === $document || !$this->normalizer->canRead($document)) {
                throw new NotFoundHttpException(\sprintf('Document %d not found.', $id));
            }
            if (!$this->authorizationChecker->isGranted($actor, DocumentVoter::DOWNLOAD, $document)) {
                throw new AccessDeniedHttpException(\sprintf('Document %d may not be downloaded.', $id));
            }
            $file = self::original($document);
            $path = $file->getMountPath();
            if (null === $path || !$this->documentsStorage->fileExists($path)) {
                throw new UnprocessableEntityHttpException(\sprintf('Document %d has no file.', $id));
            }
            $size += $file->getFilesize() ?? $this->documentsStorage->fileSize($path);
            if ($size > $this->maxSize) {
                throw new UnprocessableEntityHttpException(\sprintf('The documents are larger than the maximum of %d bytes per archive.', $this->maxSize));
            }
            $paths[$id] = $path;
            $names[$id] = $file->getFilename();
        }

        $filesystem = new Filesystem();
        $zipPath = $filesystem->tempnam(sys_get_temp_dir(), 'rz_api_zip_');
        $copies = [];
        try {
            $zip = new \ZipArchive();
            if (true !== $zip->open($zipPath, \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException('Unable to create the archive.');
            }
            $used = [];
            foreach ($paths as $id => $path) {
                // A local copy: ZipArchive reads added files on close(), strings would all stay in memory.
                $copies[] = $copy = $filesystem->tempnam(sys_get_temp_dir(), 'rz_api_zip_');
                $stream = $this->documentsStorage->readStream($path);
                $filesystem->dumpFile($copy, $stream);
                fclose($stream);
                $name = self::filename($names[$id]);
                // Unique entry names: a taken name is prefixed with the document id, again if that is taken too.
                while (isset($used[$name])) {
                    $name = $id.'-'.$name;
                }
                $used[$name] = true;
                $zip->addFile($copy, $name);
                // Media files are compressed already.
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
                $this->logPrivate($documents[$id]);
            }
            if (!$zip->close()) {
                throw new \RuntimeException('Unable to write the archive.');
            }
        } catch (\Throwable $exception) {
            $filesystem->remove($zipPath);
            throw $exception;
        } finally {
            $filesystem->remove($copies);
        }

        $response = new BinaryFileResponse($zipPath, Response::HTTP_OK, ['Content-Type' => 'application/zip'], false);
        $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'documents-'.date('Ymd-His').'.zip');
        $response->deleteFileAfterSend();

        return $response;
    }

    /**
     * The raw copy (original of a downscaled image) of the document when it has one, else the document.
     */
    private static function original(Document $document): Document
    {
        $raw = $document->getRawDocument();

        return $raw instanceof Document ? $raw : $document;
    }

    private function logPrivate(Document $document): void
    {
        if ($document->isPrivate()) {
            $this->logger->info(\sprintf('Private document downloaded: %s', $document->getFilename()), ['entity' => $document]);
        }
    }

    /**
     * File name without directory nor control characters.
     */
    private static function filename(string $filename): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', mb_scrub($filename, 'UTF-8')))));

        return '' !== $name && '.' !== $name && '..' !== $name ? $name : 'document';
    }

    /**
     * ASCII fallback of a file name for the `filename` parameter of Content-Disposition.
     */
    private static function fallback(string $filename): string
    {
        return (string) preg_replace('/[^\x20-\x7E]|[%"\/\\\\]/u', '_', $filename);
    }
}
