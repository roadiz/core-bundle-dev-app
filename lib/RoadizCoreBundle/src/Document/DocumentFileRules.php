<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use RZ\Roadiz\Documents\DownloadedFile;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Rules shared by the services storing a new document file: which files are accepted, and their MIME type.
 */
final readonly class DocumentFileRules
{
    public function __construct(
        private DocumentFactory $documentFactory,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * An upload that failed, a file type that must never be stored, or an SVG that cannot be sanitized, is a violation
     * on "file".
     */
    public function validate(File $file): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        if ($file instanceof UploadedFile && !$file->isValid()) {
            // Same messages as the File constraint; server-side failures are not the editor's to fix.
            $violations->add($this->uploadViolation($file, match ($file->getError()) {
                \UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE => 'The file is too large.',
                \UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded.',
                \UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                default => 'The file could not be uploaded.',
            }));

            return $violations;
        }
        try {
            $this->documentFactory->assertFileIsAllowed($file);
        } catch (DocumentTypeNotAllowedException $exception) {
            $extension = $exception->getExtension();
            $violations->add(new ConstraintViolation(
                $this->translator->trans('document.type_not_allowed', ['%extension%' => $extension], 'validators'),
                'document.type_not_allowed',
                ['%extension%' => $extension],
                $file,
                'file',
                self::fileName($file),
            ));
        }

        return $violations;
    }

    /**
     * The name the file was uploaded or downloaded with.
     */
    public static function fileName(File $file): string
    {
        return match (true) {
            $file instanceof UploadedFile => $file->getClientOriginalName(),
            $file instanceof DownloadedFile && '' !== (string) $file->getOriginalFilename() => (string) $file->getOriginalFilename(),
            default => $file->getFilename(),
        };
    }

    /**
     * The MIME type detected from the content (read it before the factory moves the file), the type set by the
     * factory being a fallback when the detection says nothing, or an SVG: the factory sets this type itself, once the
     * file is sanitized.
     */
    public static function mimeType(?string $detected, string $declared): string
    {
        if ('image/svg+xml' === $declared || null === $detected || 'image/svg+xml' === $detected) {
            return '' !== $declared ? $declared : ($detected ?? 'application/octet-stream');
        }
        if ('application/octet-stream' === $detected && '' !== $declared) {
            return $declared;
        }

        return $detected;
    }

    private function uploadViolation(UploadedFile $file, string $message): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $file, 'file', null);
    }
}
