<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicatorService;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class NodeDuplicateController extends AbstractController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly LogTrail $logTrail,
    ) {
    }

    #[Route(
        path: '/rz-admin/nodes/duplicate/{nodeId}',
        name: 'nodesDuplicatePage',
        requirements: ['nodeId' => '[0-9]+'],
        methods: ['GET', 'POST'],
    )]
    public function duplicateAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            message: 'Node does not exist'
        )]
        Node $existingNode,
        NodeDuplicatorService $nodeDuplicatorService,
        Actor $actor,
    ): Response {
        // Votes now: the duplicated node is created next to the original one.
        $nodeDuplicatorService->check($actor, $existingNode);

        $form = $this->createFormBuilder()->getForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->render('@RoadizRozier/nodes/duplicate.html.twig', [
                'node' => $existingNode,
                'form' => $form->createView(),
            ]);
        }

        try {
            $newNode = $nodeDuplicatorService->duplicate($actor, $existingNode);
            $this->addFlash('confirm', $this->translator->trans('duplicated.node.%name%', [
                '%name%' => $existingNode->getNodeName(),
            ]));

            return $this->redirectToRoute(
                'nodesEditPage',
                ['nodeId' => $newNode->getId()]
            );
        } catch (\Exception) {
            $this->logTrail->publishErrorMessage(
                $request,
                $this->translator->trans('impossible.duplicate.node.%name%', [
                    '%name%' => $existingNode->getNodeName(),
                ]),
                $existingNode
            );

            return $this->redirectToRoute(
                'nodesEditPage',
                ['nodeId' => $existingNode->getId()]
            );
        }
    }
}
