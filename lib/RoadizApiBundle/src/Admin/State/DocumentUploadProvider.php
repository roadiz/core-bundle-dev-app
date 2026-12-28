<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocumentUploadInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * `POST /api/admin/documents` (`deserialize: false`): reads the multipart/form-data body, parts `file`, `folder`
 * (id) and `allowDuplicates`. Another content type is a 415 (the operation is out of `/batch`, which only sends
 * JSON). The client file name is only used for the document name and type, never as a path (DocumentFactory).
 *
 * @implements ProviderInterface<AdminDocumentUploadInput>
 *
 * @internal
 */
final readonly class DocumentUploadProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminDocumentUploadInput
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        $request = $context['request'] ?? null;
        if (!$request instanceof Request || !str_starts_with(strtolower((string) $request->headers->get('CONTENT_TYPE')), 'multipart/form-data')) {
            throw new UnsupportedMediaTypeHttpException('Send the file in a multipart/form-data body.');
        }

        $folder = $request->request->get('folder');
        $folderId = null;
        if (null !== $folder && '' !== $folder) {
            $folderId = AdminQueryFilters::itemId($folder) ?? throw new UnprocessableEntityHttpException('"folder" must be a folder id.');
        }
        $file = $request->files->get('file');

        return new AdminDocumentUploadInput(
            $file instanceof UploadedFile ? $file : null,
            $folderId,
            $request->request->getBoolean('allowDuplicates'),
        );
    }
}
