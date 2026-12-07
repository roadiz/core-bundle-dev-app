<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Node\NodeFactory;
use RZ\Roadiz\CoreBundle\Node\NodeTagger;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\RozierBundle\Controller\NodeControllerTrait;
use RZ\Roadiz\RozierBundle\Form\NodesTagsType;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class NodeTagController extends AbstractController
{
    use NodeControllerTrait;

    public function __construct(
        private readonly NodeFactory $nodeFactory,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly FormFactoryInterface $formFactory,
        private readonly AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
    ) {
    }

    /**
     * Return tags form for requested node.
     */
    #[Route(
        path: '/rz-admin/nodes/edit/{nodeId}/tags',
        name: 'nodesEditTagsPage',
        requirements: [
            'nodeId' => '[0-9]+',
        ],
    )]
    public function editTagsAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            message: 'Node does not exist'
        )]
        Node $node,
        NodeTagger $nodeTagger,
        Actor $actor,
    ): Response {
        /**
         * Get all sources because if node does not have a default translation
         * we still need to get one available translation.
         *
         * @var NodesSources|null $source
         */
        $source = $this->allStatusesNodesSourcesRepository->findByNode(
            $node
        )[0] ?? null;

        if (null === $source) {
            throw new ResourceNotFoundException();
        }

        $this->denyAccessUnlessGranted(NodeVoter::EDIT_TAGS, $source);

        // Bound to a copy of the node tags: the node is changed by NodeTagger only.
        $form = $this->createForm(NodesTagsType::class, ['nodesTags' => $node->getNodesTags()->toArray()], [
            'data_class' => null,
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var iterable<NodesTags> $nodesTags */
            $nodesTags = $form->get('nodesTags')->getData() ?? [];
            $tags = [];
            foreach ($nodesTags as $nodesTag) {
                $tags[] = $nodesTag->getTag();
            }
            $nodeTagger->setTags($actor, $node, $tags);

            $this->addFlash('confirm', $this->translator->trans('node.%node%.linked.tags', [
                '%node%' => $node->getNodeName(),
            ]));

            return $this->redirectToRoute(
                'nodesEditTagsPage',
                ['nodeId' => $node->getId()]
            );
        }

        return $this->render('@RoadizRozier/nodes/editTags.html.twig', [
            'translation' => $source->getTranslation(),
            'node' => $node,
            'source' => $source,
            'form' => $form->createView(),
        ]);
    }

    #[\Override]
    protected function getNodeFactory(): NodeFactory
    {
        return $this->nodeFactory;
    }

    #[\Override]
    protected function em(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Node::class) ?? throw new \RuntimeException('No entity manager found for Node class.');
    }

    #[\Override]
    protected function createNamedFormBuilder(
        string $name = 'form',
        mixed $data = null,
        array $options = [],
    ): FormBuilderInterface {
        return $this->formFactory->createNamedBuilder(name: $name, data: $data, options: $options);
    }
}
