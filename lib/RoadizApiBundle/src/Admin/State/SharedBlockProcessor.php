<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSharedBlockPlacementInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSharedBlockShareInput;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\SharedBlockManager;
use RZ\Roadiz\CoreBundle\Node\SharedBlockPlacementInput;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/nodes/{id}/placements` and `/share` (201 with the placement), and `/unpack` (201 with the copy):
 * SharedBlockManager. An unreadable sibling or container is a 404; an unknown shared block is a 422, as one the user may
 * not reference. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminSharedBlockPlacementInput|AdminSharedBlockShareInput|AdminNode, AdminNode|JsonResponse>
 *
 * @internal
 */
final readonly class SharedBlockProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private SharedBlockManager $sharedBlockManager,
        private AdminNodeRepository $nodeRepository,
        private AdminNodeReferences $nodeReferences,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse
    {
        $item = $data instanceof AdminNode ? $data : $context['previous_data'] ?? null;
        if (!$item instanceof AdminNode) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNode::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $item->getEntity();

        if ($data instanceof AdminSharedBlockPlacementInput) {
            $input = new SharedBlockPlacementInput(
                $this->nodeRepository->find($data->sharedBlock),
                $this->nodeReferences->placement($data->placement),
                $data->title,
                $data->locales,
                $data->nodeType,
            );
            $check = fn () => $this->sharedBlockManager->checkPlace($actor, $node, $input);
            $write = fn () => $this->sharedBlockManager->place($actor, $node, $input);
        } elseif ($data instanceof AdminSharedBlockShareInput) {
            $container = null !== $data->container ? $this->nodeReferences->get($data->container) : null;
            $check = fn () => $this->sharedBlockManager->checkShare($actor, $node, $data->title, $container, $data->nodeType);
            $write = fn () => $this->sharedBlockManager->share($actor, $node, $data->title, $container, $data->nodeType);
        } else {
            $check = fn () => $this->sharedBlockManager->checkUnpack($actor, $node);
            $write = fn () => $this->sharedBlockManager->unpack($actor, $node);
        }

        return AdminDryRun::run($context, $check, fn () => $this->resource($write()));
    }

    private function resource(Node $node): AdminNode
    {
        return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
    }
}
