<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeExporter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /api/admin/node_types/export/{type}`, after the operation security (ROLE_ACCESS_NODETYPES, nothing is read
 * before): the decorated node-types as a zip archive of their Markdown documentation (`documentation`) or as
 * TypeScript declarations (`typescript`), as the back-office exports, sent as an attachment.
 *
 * @implements ProcessorInterface<null, Response>
 *
 * @internal
 */
final readonly class NodeTypeExportProcessor implements ProcessorInterface
{
    public function __construct(
        private NodeTypeExporter $nodeTypeExporter,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        if ('documentation' === $uriVariables['type']) {
            $response = new BinaryFileResponse($this->nodeTypeExporter->exportDocumentation(), Response::HTTP_OK, ['Content-Type' => 'application/zip'], false);
            $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'documentation-'.date('Ymd-His').'.zip');

            return $response->deleteFileAfterSend();
        }

        return new Response($this->nodeTypeExporter->exportTypescriptDeclarations(), Response::HTTP_OK, [
            'Content-Type' => 'application/x-typescript',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'roadiz-app-'.date('Ymd-His').'.d.ts'),
        ]);
    }
}
