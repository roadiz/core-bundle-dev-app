<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Ajax\Tree;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Repository\NotPublishedNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\RozierBundle\Controller\Ajax\AbstractAjaxController;
use RZ\Roadiz\RozierBundle\Widget\NodeTreeWidget;
use RZ\Roadiz\RozierBundle\Widget\TreeWidgetFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class AjaxNodeTreeController extends AbstractAjaxController
{
    public function __construct(
        private readonly NodeChrootResolver $nodeChrootResolver,
        private readonly TreeWidgetFactory $treeWidgetFactory,
        private readonly NodeTypes $nodeTypesBag,
        private readonly Environment $twig,
        private readonly NotPublishedNodeRepository $notPublishedNodeRepository,
        ManagerRegistry $managerRegistry,
        SerializerInterface $serializer,
        TranslatorInterface $translator,
    ) {
        parent::__construct($managerRegistry, $serializer, $translator);
    }

    #[Route(
        path: '/rz-admin/ajax/nodes/tree',
        name: 'nodesTreeAjax',
        methods: ['GET'],
        format: 'json'
    )]
    public function getTreeAction(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODES');
        $translation = $this->getTranslation($request);

        /** @var NodeTreeWidget|null $nodeTree */
        $nodeTree = null;
        /** @var NodeType[] $linkedTypes */
        $linkedTypes = [];
        $assignation = [];

        switch ($request->query->get('_action')) {
            /*
             * Inner node edit for nodeTree
             */
            case 'requestNodeTree':
                $node = null;
                if ($request->query->get('parentNodeId') > 0) {
                    $node = $this->notPublishedNodeRepository->find((int) $request->query->get('parentNodeId'));
                }
                if (null !== $node) {
                    $this->denyAccessUnlessGranted(NodeVoter::READ, $node);
                } elseif (null !== $this->getUser()) {
                    // Unknown or missing parent: start from the user chroot (root tree without chroot).
                    $node = $this->nodeChrootResolver->getChroot($this->getUser());
                }

                $nodeTree = $this->treeWidgetFactory->createNodeTree($node, $translation);

                if (
                    $request->query->get('tagId')
                    && $request->query->get('tagId') > 0
                ) {
                    $filterTag = $this->managerRegistry
                        ->getRepository(Tag::class)
                        ->find((int) $request->query->get('tagId'));

                    $nodeTree->setTag($filterTag);
                }

                /*
                 * Filter view with only listed node-types
                 */
                $linkedTypesNames = $request->query->all('linkedTypes');
                if (count($linkedTypesNames) > 0) {
                    /*
                     * Linked types must be NodeType entities, not only string
                     * to expose name and displayName to ajax responses.
                     */
                    $linkedTypes = array_filter(array_map(fn (string $typeName) => $this->nodeTypesBag->get($typeName), $linkedTypesNames));

                    $nodeTree->setAdditionalCriteria([
                        'nodeTypeName' => $linkedTypesNames,
                    ]);
                }

                $assignation['mainTree'] = false;

                if (true === (bool) $request->query->get('stackTree')) {
                    $nodeTree->setStackTree(true);
                }
                break;
                /*
                 * Main panel tree nodeTree
                 */
            case 'requestMainTree':
                $parent = null;
                if (null !== $this->getUser()) {
                    $parent = $this->nodeChrootResolver->getChroot($this->getUser());
                }

                $nodeTree = $this->treeWidgetFactory->createRootNodeTree($parent, $translation);
                $assignation['mainTree'] = true;
                break;
        }

        $assignation['tree'] = $nodeTree;
        $assignation['tree_type'] = 'node';
        // Need to expose linkedTypes to add data-attributes on widget again
        $assignation['linkedTypes'] = $linkedTypes;

        return $this->createSerializedResponse([
            'statusCode' => '200',
            'status' => 'success',
            'tree_type' => $assignation['tree_type'],
            'linkedTypes' => $linkedTypes,
            'nodeTree' => trim($this->twig->render('@RoadizRozier/ui/components/rz_tree.html.twig', $assignation)),
        ]);
    }
}
