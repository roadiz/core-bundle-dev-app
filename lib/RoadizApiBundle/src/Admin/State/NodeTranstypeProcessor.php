<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTranstypeInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Node\NodeTranstyperService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * `POST /api/admin/nodes/{id}/transtype`: NodeTranstyperService, 200 with the node. An unknown node-type is a 422.
 * See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeTranstypeInput, AdminNode|JsonResponse>
 *
 * @internal
 */
final readonly class NodeTranstypeProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeTranstyperService $nodeTranstyper,
        private NodeTypes $nodeTypes,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminNodeTranstypeInput || !$previous instanceof AdminNode) {
            throw new \LogicException(\sprintf('Expected %s on a node.', AdminNodeTranstypeInput::class));
        }
        $nodeType = $this->nodeTypes->get($data->nodeType) ?? throw new ValidationException(new ConstraintViolationList([new ConstraintViolation(\sprintf('Unknown node-type "%s", see /api/admin/node_types.', $data->nodeType), null, [], $data, 'nodeType', $data->nodeType)]));
        $actor = $this->adminAuthentication->getActor();
        $node = $previous->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeTranstyper->check($actor, $node, $nodeType),
            function () use ($actor, $node, $nodeType): AdminNode {
                $node = $this->nodeTranstyper->transtype($actor, $node, $nodeType);

                return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
            },
        );
    }
}
