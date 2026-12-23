<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents;

use enshrined\svgSanitize\Sanitizer;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\MountManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use RZ\Roadiz\Documents\Models\DisplayableInterface;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\FileHashInterface;
use RZ\Roadiz\Documents\Models\FolderInterface;
use RZ\Roadiz\Documents\Models\SizeableInterface;
use RZ\Roadiz\Documents\Models\TimeableInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Create documents from UploadedFile.
 *
 * Factory methods do not flush, only persist in order to use it in loops.
 */
abstract class AbstractDocumentFactory
{
    private ?File $file = null;
    private ?FolderInterface $folder = null;

    public function __construct(
        protected readonly FilesystemOperator $documentsStorage,
        protected readonly DocumentFinderInterface $documentFinder,
        protected readonly LoggerInterface $logger,
    ) {
        if (!$documentsStorage instanceof MountManager) {
            trigger_error('Document Storage must be a MountManager to address public and private files.', E_USER_WARNING);
        }
    }

    /**
     * @deprecated since 2.7.62, pass the file to createFromFile() or replaceFile() instead
     */
    public function getFile(): File
    {
        trigger_deprecation('roadiz/documents', '2.7.62', 'Method "%s()" is deprecated, pass the file to "createFromFile()" or "replaceFile()" instead.', __METHOD__);

        return $this->getStoredFile();
    }

    /**
     * @deprecated since 2.7.62, pass the file to createFromFile() or replaceFile() instead
     *
     * @return $this
     */
    public function setFile(File $file): static
    {
        trigger_deprecation('roadiz/documents', '2.7.62', 'Method "%s()" is deprecated, pass the file to "createFromFile()" or "replaceFile()" instead.', __METHOD__);
        $this->file = $file;

        return $this;
    }

    /**
     * @deprecated since 2.7.62, pass the folder to createFromFile() instead
     */
    public function getFolder(): ?FolderInterface
    {
        trigger_deprecation('roadiz/documents', '2.7.62', 'Method "%s()" is deprecated, pass the folder to "createFromFile()" instead.', __METHOD__);

        return $this->folder;
    }

    /**
     * @deprecated since 2.7.62, pass the folder to createFromFile() instead
     *
     * @return $this
     */
    public function setFolder(?FolderInterface $folder = null): static
    {
        trigger_deprecation('roadiz/documents', '2.7.62', 'Method "%s()" is deprecated, pass the folder to "createFromFile()" instead.', __METHOD__);
        $this->folder = $folder;

        return $this;
    }

    /**
     * Clears the file and folder set with the deprecated setters, so they never leak to the next request.
     */
    public function reset(): void
    {
        $this->file = null;
        $this->folder = null;
    }

    private function getStoredFile(): File
    {
        if (null === $this->file) {
            throw new \BadMethodCallException('File should be defined before using it.');
        }

        return $this->file;
    }

    /**
     * Special case for SVG without XML statement.
     */
    protected function parseSvgMimeType(DocumentInterface $document): void
    {
        if (
            ('text/plain' === $document->getMimeType() || 'text/html' === $document->getMimeType())
            && preg_match('#\.svg$#', $document->getFilename())
        ) {
            $this->logger->debug('Uploaded a SVG without xml declaration. Presuming it’s a valid SVG file.');
            $document->setMimeType('image/svg+xml');
        }
    }

    abstract protected function createDocument(): DocumentInterface;

    abstract protected function persistDocument(DocumentInterface $document): void;

    protected function getHashAlgorithm(): string
    {
        return 'sha256';
    }

    /**
     * Web-executable file extensions that must never be stored, whatever their declared MIME type.
     *
     * Other XML files (.xml, .kml, .gpx, .rdf…) are data files: they are stored, and the web server must sandbox them.
     *
     * SVG is intentionally excluded: it is a legitimate image type. Its content is
     * sanitized synchronously by sanitizeSvgFileIfNeeded() before storage, and reprocessed
     * asynchronously by DocumentSvgMessageHandler afterward.
     *
     * @return string[]
     */
    protected function getForbiddenFileExtensions(): array
    {
        return [
            // Server-interpreted
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phtml', 'phtm', 'pht', 'phar', 'phpt',
            'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
            'asp', 'aspx', 'asa', 'asax', 'ascx', 'ashx', 'asmx', 'cer',
            'jsp', 'jspx', 'jsw', 'jsv', 'jspf',
            'jhtml', 'shtml', 'shtm', 'stm',
            'htaccess', 'htpasswd',
            // Browser-executable
            'html', 'htm', 'xhtml', 'xht', 'hta', 'mht', 'mhtml', 'js', 'mjs', 'swf',
            'svgz', 'rss', 'atom', 'xspf', 'xsl', 'xslt', 'xul', 'xbl', 'htc',
        ];
    }

    /**
     * Checks every extension of the filename (what follows its first dot) against the forbidden ones,
     * so double extensions (e.g. "shell.php.jpg") and leading-dot files (e.g. ".htaccess") are caught.
     */
    public function isFilenameAllowed(string $filename): bool
    {
        return null === $this->findForbiddenExtension($filename);
    }

    /**
     * @return string|null The forbidden segment that matched, or null if none did
     */
    private function findForbiddenExtension(string $filename): ?string
    {
        $forbidden = array_map(strtolower(...), $this->getForbiddenFileExtensions());
        // Also check the name as it is stored (transliterated to ASCII), so look-alike
        // characters cannot spell a forbidden extension.
        $segments = [
            ...\array_slice(explode('.', strtolower($filename)), 1),
            ...\array_slice(explode('.', DownloadedFile::sanitizeFilename($filename)), 1),
        ];

        foreach ($segments as $segment) {
            if ('' !== $segment && \in_array($segment, $forbidden, true)) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * Checks that a file can be stored: its name, and that it can be sanitized when it is an SVG. The file is not changed.
     *
     * @throws DocumentTypeNotAllowedException
     */
    public function assertFileIsAllowed(File $file): void
    {
        $this->assertFileTypeIsAllowed($this->getFileNameOf($file));
        $this->getSanitizedSvg($file, $this->getDeclaredMimeType($file));
    }

    /**
     * @throws DocumentTypeNotAllowedException
     */
    private function assertFileTypeIsAllowed(string $filename): void
    {
        $forbiddenExtension = $this->findForbiddenExtension($filename);
        if (null !== $forbiddenExtension) {
            throw new DocumentTypeNotAllowedException($filename, $forbiddenExtension);
        }
    }

    /**
     * Sanitize SVG file content on disk before it is moved to its final storage location.
     *
     * SVG cannot be denylisted by extension (legitimate image type), but it can carry
     * inline <script>/event-handler XSS. Declared MIME and file name are chosen by the sender, so
     * this also triggers on an SVG content regardless of both. This runs
     * synchronously (unlike the async DocumentSvgMessageHandler triggered after storage)
     * so no unsanitized SVG is ever servable, even briefly.
     *
     * @return string|null the sanitized content, null when the file is not an SVG
     *
     * @throws DocumentTypeNotAllowedException when it cannot be sanitized
     */
    private function getSanitizedSvg(File $file, string $mimeType): ?string
    {
        $isSvg = 'image/svg+xml' === $mimeType
            // Stored name (transliterated to ASCII): look-alike characters cannot hide ".svg"
            || 'svg' === pathinfo(DownloadedFile::sanitizeFilename($this->getFileNameOf($file)), PATHINFO_EXTENSION)
            || $this->hasSvgContent($file);

        if (!$isSvg) {
            return null;
        }

        $dirtySvg = file_get_contents($file->getPathname());
        if (false === $dirtySvg) {
            return null;
        }

        $sanitizer = new Sanitizer();
        $sanitizer->minify(true);
        $cleanSvg = $sanitizer->sanitize($dirtySvg);

        if (false === $cleanSvg) {
            $this->logger->warning('SVG file could not be sanitized.', ['filename' => $this->getFileNameOf($file)]);

            throw new DocumentTypeNotAllowedException($this->getFileNameOf($file), 'svg');
        }

        return $cleanSvg;
    }

    private function writeSanitizedSvg(File $file, DocumentInterface $document, ?string $cleanSvg): void
    {
        if (null !== $cleanSvg) {
            file_put_contents($file->getPathname(), $cleanSvg);
            $document->setMimeType('image/svg+xml');
        }
    }

    private function getDeclaredMimeType(File $file): string
    {
        return $file instanceof UploadedFile ? $file->getClientMimeType() : $file->getMimeType() ?? '';
    }

    /**
     * Whether the root element of the file is an SVG one.
     */
    private function hasSvgContent(File $file): bool
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $reader = \XMLReader::open($file->getPathname(), null, \LIBXML_NONET);
            while ($reader instanceof \XMLReader && $reader->read()) {
                if (\XMLReader::ELEMENT === $reader->nodeType) {
                    return 'svg' === strtolower($reader->localName);
                }
            }

            return false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Creates a document from a local file. Be careful, this method does not flush, only
     * persists the new Document.
     *
     * @param bool $allowDuplicates Default false, always import new document even if file already exists
     *
     * @return DocumentInterface|null null when the uploaded file is not valid
     *
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    public function createFromFile(File $file, ?FolderInterface $folder = null, bool $allowDuplicates = false): ?DocumentInterface
    {
        if ($file instanceof UploadedFile && !$file->isValid()) {
            return null;
        }

        $fileName = $this->getFileNameOf($file);
        $this->assertFileTypeIsAllowed($fileName);

        $fileHash = hash_file($this->getHashAlgorithm(), $file->getPathname());

        /*
         * Serve already existing Document
         */
        if (false !== $fileHash && !$allowDuplicates) {
            $existingDocument = $this->documentFinder->findOneByHashAndAlgorithm($fileHash, $this->getHashAlgorithm());
            // Never reuse a private document: its file and metadata must not be shared with the uploader.
            if (null !== $existingDocument && !$existingDocument->isPrivate()) {
                /*
                 * If existing document is a RAW, serve its downscaled version
                 */
                if (null !== $existingDownscaledDocument = $existingDocument->getDownscaledDocument()) {
                    $existingDocument = $existingDownscaledDocument;
                }
                if (null !== $folder) {
                    $existingDocument->addFolder($folder);
                    $folder->addDocument($existingDocument);
                }
                $this->logger->info(sprintf(
                    'File %s already exists with same checksum, do not upload it twice.',
                    $existingDocument->getFilename()
                ), [
                    'path' => $existingDocument->getMountPath(),
                ]);
                (new Filesystem())->remove($file->getPathname());

                return $existingDocument;
            }
        }

        $document = $this->createDocument();
        $document->setFilename($fileName);
        $document->setMimeType($this->getDeclaredMimeType($file));

        $this->parseSvgMimeType($document);

        if (
            $document instanceof FileHashInterface
            && false !== $fileHash
        ) {
            $document->setFileHash($fileHash);
            $document->setFileHashAlgorithm($this->getHashAlgorithm());
        }

        $this->writeSanitizedSvg($file, $document, $this->getSanitizedSvg($file, $document->getMimeType() ?? ''));
        $this->moveFile($file, $document);
        $this->persistDocument($document);

        if (null !== $folder) {
            $document->addFolder($folder);
            $folder->addDocument($document);
        }

        return $document;
    }

    /**
     * Creates and persists a document without any file. Be careful, this method does not flush.
     */
    public function createEmpty(): DocumentInterface
    {
        $document = $this->createDocument();
        $this->persistDocument($document);

        return $document;
    }

    /**
     * Replaces the file of an existing document. Be careful, this method does not flush.
     *
     * The new file is stored in a new folder; the previous file is left in place until the change is flushed.
     * Metadata derived from the previous file is replaced: the hash is read from the new file (before the SVG
     * sanitization), the size, duration and average color are cleared for message handlers to compute them again.
     *
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    public function replaceFile(DocumentInterface $document, File $file): DocumentInterface
    {
        if (
            $file instanceof UploadedFile
            && !$file->isValid()
        ) {
            return $document;
        }

        $fileName = $this->getFileNameOf($file);
        $this->assertFileTypeIsAllowed($fileName);
        $mimeType = $this->getDeclaredMimeType($file);
        // Before any change of the document: an SVG may be refused.
        $cleanSvg = $this->getSanitizedSvg($file, $mimeType);

        // Never delete the previous file here: it is deleted once the change is committed, when
        // the stored document listener sees the folder change. A new folder also busts caches.
        $document->setFolder(DocumentFolderGenerator::generateFolderName());
        $document->setFilename($fileName);
        $document->setMimeType($mimeType);
        $this->parseSvgMimeType($document);
        // Hashed before the SVG sanitization, as createFromFile() does: duplicates are found by the uploaded content.
        $this->replaceDerivedMetadata($document, $file);
        $this->writeSanitizedSvg($file, $document, $cleanSvg);
        $this->moveFile($file, $document);

        return $document;
    }

    /**
     * Size handlers skip documents which already have a size: the previous one must not survive.
     */
    private function replaceDerivedMetadata(DocumentInterface $document, File $file): void
    {
        $fileHash = hash_file($this->getHashAlgorithm(), $file->getPathname());
        if ($document instanceof FileHashInterface && false !== $fileHash) {
            $document->setFileHash($fileHash);
            $document->setFileHashAlgorithm($this->getHashAlgorithm());
        }
        if ($document instanceof SizeableInterface) {
            $document->setImageWidth(0);
            $document->setImageHeight(0);
        }
        if ($document instanceof TimeableInterface) {
            $document->setMediaDuration(0);
        }
        if ($document instanceof DisplayableInterface) {
            $document->setImageAverageColor(null);
        }
    }

    /**
     * Create a document from UploadedFile, Be careful, this method does not flush, only
     * persists current Document.
     *
     * @deprecated since 2.7.62, use createFromFile() or createEmpty() instead
     *
     * @param bool $allowEmpty      Default false, requires a local file to create new document entity
     * @param bool $allowDuplicates Default false, always import new document even if file already exists
     *
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    public function getDocument(bool $allowEmpty = false, bool $allowDuplicates = false): ?DocumentInterface
    {
        trigger_deprecation('roadiz/documents', '2.7.62', 'Method "%s()" is deprecated, use "createFromFile()" or "createEmpty()" instead.', __METHOD__);

        $file = $allowEmpty ? $this->file : $this->getStoredFile();
        if (null === $file) {
            return $this->createEmpty();
        }

        return $this->createFromFile($file, $this->folder, $allowDuplicates);
    }

    /**
     * Updates a document from UploadedFile, Be careful, this method does not flush.
     *
     * @deprecated since 2.7.62, use replaceFile() instead
     *
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    public function updateDocument(DocumentInterface $document): DocumentInterface
    {
        trigger_deprecation('roadiz/documents', '2.7.62', 'Method "%s()" is deprecated, use "replaceFile()" instead.', __METHOD__);

        return $this->replaceFile($document, $this->getStoredFile());
    }

    /**
     * @throws FilesystemException
     */
    public function moveFile(File $localFile, DocumentInterface $document): void
    {
        if (null !== $document->getMountPath()) {
            $stream = fopen($localFile->getPathname(), 'r');
            $this->documentsStorage->writeStream(
                $document->getMountPath(),
                $stream
            );
            if (is_resource($stream)) {
                fclose($stream);
            }
            (new Filesystem())->remove($localFile->getPathname());
        }
    }

    /**
     * File name of the file set with the deprecated setFile().
     */
    protected function getFileName(): string
    {
        return $this->getFileNameOf($this->getStoredFile());
    }

    private function getFileNameOf(File $file): string
    {
        if ($file instanceof UploadedFile) {
            return $file->getClientOriginalName();
        }
        if (
            $file instanceof DownloadedFile
            && null !== $file->getOriginalFilename()
            && '' !== $file->getOriginalFilename()
        ) {
            return $file->getOriginalFilename();
        }

        return $file->getFilename();
    }

    /**
     * Create a Document from an external URL.
     *
     * @throws FilesystemException
     */
    public function getDocumentFromUrl(string $downloadUrl): ?DocumentInterface
    {
        $downloadedFile = DownloadedFile::fromUrl($downloadUrl);
        if (null !== $downloadedFile) {
            return $this->createFromFile($downloadedFile, $this->folder);
        }

        return null;
    }
}
