<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeDuplicateInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeMoveInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicatorService;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/nodes/{id}/duplicate`: NodeDuplicatorService, 201 with the copy. An unreadable parent or sibling
 * is a 404. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeDuplicateInput, AdminNode|JsonResponse>
 *
 * @internal
 */
final readonly class NodeDuplicateProcessor implements ProcessorInterface
{
    /** Last among the siblings, as the back-office paste. */
    private const float LAST = 99999999;

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeDuplicatorService $nodeDuplicator,
        private AdminNodeReferences $nodeReferences,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminNodeDuplicateInput || !$previous instanceof AdminNode) {
            throw new \LogicException(\sprintf('Expected %s on a node.', AdminNodeDuplicateInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $source = $previous->getEntity();
        $after = null !== $data->after ? $this->nodeReferences->get($data->after) : null;
        $before = null !== $data->before ? $this->nodeReferences->get($data->before) : null;
        // No placement at all: next to the original.
        $placement = AdminNodeMoveInput::CURRENT_PARENT === $data->parent && null === $after && null === $before
            ? null
            : new LeafMoveInput(
                match ($data->parent) {
                    AdminNodeMoveInput::CURRENT_PARENT => $source->getParent(),
                    null => null,
                    default => $this->nodeReferences->get($data->parent),
                },
                null === $after && null === $before ? self::LAST : null,
                $after,
                $before,
            );

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeDuplicator->check($actor, $source, $placement),
            function () use ($actor, $source, $placement): AdminNode {
                $copy = $this->nodeDuplicator->duplicate($actor, $source, $placement);

                return $this->normalizer->toResource($copy, true, null, $this->normalizer->ancestors($copy, null));
            },
        );
    }
}
