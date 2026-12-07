<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\NodeTranstyperService;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\RozierBundle\Form\TranstypeType;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Error\RuntimeError;

#[AsController]
final class TranstypeController extends AbstractController
{
    public function __construct(
        private readonly DecoratedNodeTypes $nodeTypesBag,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws RuntimeError
     * @throws \Exception
     */
    #[Route(
        path: '/rz-admin/nodes/edit/{nodeId}/transtype',
        name: 'nodesTranstypePage',
        requirements: [
            'nodeId' => '[0-9]+',
        ],
    )]
    public function transtypeAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            evictCache: true,
            message: 'Node does not exist',
        )]
        Node $node,
        NodeTranstyperService $nodeTranstyperService,
        Actor $actor,
    ): Response {
        /*
         * Transtype is only available for higher rank users
         */
        $this->denyAccessUnlessGranted(NodeVoter::TRANSTYPE, $node);

        $form = $this->createForm(TranstypeType::class, null, [
            'currentType' => $this->nodeTypesBag->get($node->getNodeTypeName()),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            $newNodeType = $this->nodeTypesBag->get($data['nodeTypeName']);
            if (null === $newNodeType) {
                throw new \RuntimeException('Selected node type does not exist.');
            }

            $check = $nodeTranstyperService->check($actor, $node, $newNodeType);
            foreach ($check->violations as $violation) {
                $form->addError(new FormError((string) $violation->getMessage()));
            }
            if ($check->isValid()) {
                $nodeTranstyperService->transtype($actor, $node, $newNodeType);
                $this->addFlash('confirm', $this->translator->trans('%node%.transtyped_to.%type%', [
                    '%node%' => $node->getNodeName(),
                    '%type%' => $newNodeType->getName(),
                ]));
                foreach ($check->warnings as $warning) {
                    $this->addFlash('warning', $warning);
                }

                return $this->redirectToRoute('nodesEditSourcePage', [
                    'nodeId' => $node->getId(),
                    'translationId' => ($node->getNodeSources()->first() ?: null)?->getTranslation()->getId(),
                ]);
            }
        }

        return $this->render('@RoadizRozier/nodes/transtype.html.twig', [
            'node' => $node,
            'form' => $form->createView(),
            'parentNode' => $node->getParent(),
            'type' => $node->getNodeTypeName(),
        ]);
    }
}
