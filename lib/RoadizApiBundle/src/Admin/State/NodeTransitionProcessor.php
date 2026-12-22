<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Node\NodeStatusTransitioner;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * `DELETE /api/admin/nodes/{id}` (the `delete` transition, descendants included, 204) and
 * `POST /api/admin/nodes/{id}/{transition}` (`?recursive=1` for descendants, 200 with the node): NodeStatusTransitioner,
 * which votes the transition on every node. A transition not enabled on the node is a 422. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNode, AdminNode|JsonResponse|null>
 *
 * @internal
 */
final readonly class NodeTransitionProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeStatusTransitioner $transitioner,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse|null
    {
        $request = $context['request'] ?? null;
        if (!$data instanceof AdminNode || !$request instanceof Request) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNode::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $data->getEntity();
        $delete = $operation instanceof DeleteOperationInterface;
        $transition = $delete ? 'delete' : $request->attributes->get('transition');
        if (!\is_string($transition)) {
            throw new \LogicException('Expected a transition.');
        }
        // Delete always moves descendants to the trash, as the back-office and the bulk action.
        $recursive = $delete || '1' === $request->query->get('recursive');

        return AdminDryRun::run(
            $context,
            fn () => $this->transitioner->check($actor, $node, $transition, $recursive),
            function () use ($actor, $node, $transition, $recursive, $delete): ?AdminNode {
                $this->transitioner->apply($actor, $node, $transition, $recursive);

                return $delete ? null : $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
            },
        );
    }
}
