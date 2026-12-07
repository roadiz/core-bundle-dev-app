<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Form\RealmNodeType;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\NodeRealmManager;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RealmNodeController extends AbstractController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/rz-admin/nodes/realms/{id}',
        name: 'nodesRealmsPage',
        requirements: [
            'id' => '[0-9]+',
        ],
    )]
    public function defaultAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(id)',
            message: 'Node does not exist'
        )]
        Node $node,
        NodeRealmManager $nodeRealmManager,
        RealmNodeRepository $realmNodeRepository,
        Actor $actor,
    ): Response {
        $this->denyAccessUnlessGranted(NodeVoter::EDIT_REALMS, $node);

        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $nodeSource = $node->getNodeSources()->first();
        if (!$nodeSource instanceof NodesSources) {
            throw new ResourceNotFoundException();
        }

        $form = $this->createForm(RealmNodeType::class, $realmNode);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // The form realm node is not saved: NodeRealmManager makes the node join the realm.
            $check = $nodeRealmManager->checkJoin($actor, $node, $realmNode->getRealm(), $realmNode->getInheritanceType());
            foreach ($check->violations as $violation) {
                $form->addError(new FormError((string) $violation->getMessage()));
            }
            if ($check->isValid()) {
                $nodeRealmManager->join($actor, $node, $realmNode->getRealm(), $realmNode->getInheritanceType());
                $this->addFlash('confirm', $this->translator->trans(
                    'node.%node%.joined.%realm%',
                    [
                        '%node%' => $nodeSource->getTitle(),
                        '%realm%' => $realmNode->getRealm()->getName(),
                    ]
                ));

                return $this->redirectToRoute('nodesRealmsPage', [
                    'id' => $node->getId(),
                ]);
            }
        }

        return $this->render('@RoadizRozier/nodes/realms.html.twig', [
            'node' => $node,
            'source' => $nodeSource,
            'form' => $form->createView(),
            'translation' => $nodeSource->getTranslation(),
            'nodeRealms' => $realmNodeRepository->findByNode($node),
        ]);
    }

    #[Route(
        path: '/rz-admin/nodes/realms/{id}/delete/{realmNodeId}',
        name: 'nodesRealmsDeletePage',
        requirements: [
            'id' => '[0-9]+',
            'realmNodeId' => '[0-9]+',
        ],
    )]
    public function deleteAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(id)',
            message: 'Node does not exist'
        )]
        Node $node,
        #[MapEntity(
            expr: 'repository.find(realmNodeId)',
            message: 'Realm node does not exist'
        )]
        RealmNode $realmNode,
        NodeRealmManager $nodeRealmManager,
        Actor $actor,
    ): Response {
        if ($realmNode->getNode()->getId() !== $node->getId()) {
            throw $this->createNotFoundException('Realm node does not belong to this node');
        }
        $this->denyAccessUnlessGranted(NodeVoter::EDIT_REALMS, $realmNode->getNode());

        $nodeSource = $node->getNodeSources()->first();
        if (!$nodeSource instanceof NodesSources) {
            throw new ResourceNotFoundException();
        }

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $nodeRealmManager->leave($actor, $realmNode);
            $this->addFlash('confirm', $this->translator->trans(
                'node.%node%.left.%realm%',
                [
                    '%node%' => $nodeSource->getTitle(),
                    '%realm%' => $realmNode->getRealm()->getName(),
                ]
            ));

            return $this->redirectToRoute('nodesRealmsPage', [
                'id' => $node->getId(),
            ]);
        }

        return $this->render('@RoadizRozier/nodes/deleteRealm.html.twig', [
            'form' => $form->createView(),
            'node' => $node,
            'source' => $nodeSource,
            'realmNode' => $realmNode,
            'translation' => $nodeSource->getTranslation(),
        ]);
    }
}
