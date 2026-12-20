<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\NodeType;

use RZ\Roadiz\CoreBundle\NodeType\NodeTypeExporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;

#[AsController]
final class NodeTypeExportController extends AbstractController
{
    public function __construct(
        private readonly NodeTypeExporter $nodeTypeExporter,
    ) {
    }

    public function exportDocumentationAction(Request $request): BinaryFileResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODETYPES');

        $response = new BinaryFileResponse($this->nodeTypeExporter->exportDocumentation(), Response::HTTP_OK, ['Content-Type' => 'application/zip']);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'documentation-'.date('Y-m-d-H-i-s').'.zip'
        );
        $response->deleteFileAfterSend(true);

        return $response;
    }

    public function exportTypeScriptDeclarationAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODETYPES');

        $fileName = 'roadiz-app-'.date('Ymd-His').'.d.ts';
        $response = new Response($this->nodeTypeExporter->exportTypescriptDeclarations(), Response::HTTP_OK, [
            'Content-type' => 'application/x-typescript',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
        $response->prepare($request);

        return $response;
    }
}
