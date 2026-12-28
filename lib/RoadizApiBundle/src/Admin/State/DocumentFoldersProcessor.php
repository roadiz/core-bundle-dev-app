<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminFolderReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocumentFoldersInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Document\DocumentFolderLinker;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `PUT /api/admin/documents/{id}/folders`: DocumentFolderLinker::setFolders, which votes ATTACH on each added or
 * removed folder (folders the user cannot read are kept), 200 with the document. An unreadable folder is a 404. See
 * AdminDryRun.
 *
 * @implements ProcessorInterface<AdminDocumentFoldersInput, AdminDocument|JsonResponse>
 *
 * @internal
 */
final readonly class DocumentFoldersProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private DocumentFolderLinker $documentFolderLinker,
        private AdminFolderReferences $folderReferences,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminDocument|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminDocumentFoldersInput || !$previous instanceof AdminDocument) {
            throw new \LogicException(\sprintf('Expected %s on a document.', AdminDocumentFoldersInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $document = $previous->getEntity();
        $folders = array_values(array_map(fn (mixed $id) => $this->folderReferences->get((int) $id), array_unique($data->folders, \SORT_REGULAR)));

        return AdminDryRun::run(
            $context,
            fn () => $this->documentFolderLinker->checkSetFolders($actor, $document, $folders),
            function () use ($actor, $document, $folders): AdminDocument {
                $this->documentFolderLinker->setFolders($actor, $document, $folders);

                return $this->normalizer->toResource($document);
            },
        );
    }
}
