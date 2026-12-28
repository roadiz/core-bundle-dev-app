<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdateInput;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `PATCH /api/admin/documents/{id}`: a merge-patch (AdminMergePatch) of the metadata of FIELDS, other properties
 * ignored (`mimeType`, the file, folders and thumbnails are not edited here). DocumentUpdater votes each changed value
 * (RENAME, TOGGLE_PRIVATE, EDIT_CREATION_DATE, EDIT_LIMITATIONS), validates (a renamed file keeps its extension),
 * saves and logs; 200 with the document. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminDocument, AdminDocument|JsonResponse>
 *
 * @internal
 */
final readonly class DocumentPatchProcessor implements ProcessorInterface
{
    public const array FIELDS = [
        'filename',
        'private',
        'embedId',
        'embedPlatform',
        'imageAverageColor',
        'imageWidth',
        'imageHeight',
        'mediaDuration',
        'imageCropAlignment',
        'hotspot',
        'createdAt',
        'copyrightValidSince',
        'copyrightValidUntil',
    ];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminMergePatch $mergePatch,
        private DocumentUpdater $documentUpdater,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminDocument|JsonResponse
    {
        if (!$data instanceof AdminDocument) {
            throw new \LogicException(\sprintf('Expected %s.', AdminDocument::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $document = $data->getEntity();
        $input = $this->mergePatch->apply(
            DocumentUpdateInput::fromDocument($document),
            AdminMergePatch::body($context['request'] ?? null),
            self::FIELDS,
        );

        return AdminDryRun::run(
            $context,
            fn () => $this->documentUpdater->check($actor, $document, $input),
            fn () => $this->normalizer->toResource($this->documentUpdater->update($actor, $document, $input)),
        );
    }
}
