<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Ajax;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Repository\NotPublishedNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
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

        switch ($request->get('_action')) {
            /*
             * Inner node edit for nodeTree
             */
            case 'requestNodeTree':
                $node = null;
                if ($request->get('parentNodeId') > 0) {
                    $node = $this->notPublishedNodeRepository->find((int) $request->get('parentNodeId'));
                }
                if (null !== $node) {
                    $this->denyAccessUnlessGranted(NodeVoter::READ, $node);
                } elseif (null !== $this->getUser()) {
                    // Unknown or missing parent: start from the user chroot (root tree without chroot).
                    $node = $this->nodeChrootResolver->getChroot($this->getUser());
                }

                $nodeTree = $this->treeWidgetFactory->createNodeTree($node, $translation);

                if (
                    $request->get('tagId')
                    && $request->get('tagId') > 0
                ) {
                    $filterTag = $this->managerRegistry
                        ->getRepository(Tag::class)
                        ->find((int) $request->get('tagId'));

                    $nodeTree->setTag($filterTag);
                }

                /*
                 * Filter view with only listed node-types
                 */
                $linkedTypesNames = $request->get('linkedTypes', []);
                if (is_array($linkedTypesNames) && count($linkedTypesNames) > 0) {
                    /*
                     * Linked types must be NodeType entities, not only string
                     * to expose name and displayName to ajax responses.
                     */
                    $linkedTypes = array_filter(array_map(fn (string $typeName) => $this->nodeTypesBag->get($typeName), $linkedTypesNames));

                    $nodeTree->setAdditionalCriteria([
                        'nodeTypeName' => $linkedTypesNames,
                    ]);
                }

                $assignation['mainNodeTree'] = false;

                if (true === (bool) $request->get('stackTree')) {
                    $nodeTree->setStackTree(true);
                }
                break;
                /*
                 * Main panel tree nodeTree
                 */
            case 'requestMainNodeTree':
                $parent = null;
                if (null !== $this->getUser()) {
                    $parent = $this->nodeChrootResolver->getChroot($this->getUser());
                }

                $nodeTree = $this->treeWidgetFactory->createRootNodeTree($parent, $translation);
                $assignation['mainNodeTree'] = true;
                break;
        }

        $assignation['nodeTree'] = $nodeTree;
        // Need to expose linkedTypes to add data-attributes on widget again
        $assignation['linkedTypes'] = $linkedTypes;

        return $this->createSerializedResponse([
            'statusCode' => '200',
            'status' => 'success',
            'linkedTypes' => $linkedTypes,
            'nodeTree' => trim($this->twig->render('@RoadizRozier/widgets/nodeTree/nodeTree.html.twig', $assignation)),
        ]);
    }
}
