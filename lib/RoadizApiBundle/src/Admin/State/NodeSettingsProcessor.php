<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSettingsInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Node\NodeSettingsInput;
use RZ\Roadiz\CoreBundle\Node\NodeUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `PATCH /api/admin/nodes/{id}`: NodeUpdater, which votes each changed setting, 200 with the node. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeSettingsInput, AdminNode|JsonResponse>
 */
final readonly class NodeSettingsProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUpdater $nodeUpdater,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminNodeSettingsInput || !$previous instanceof AdminNode) {
            throw new \LogicException(\sprintf('Expected %s on a node.', AdminNodeSettingsInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $previous->getEntity();
        $input = NodeSettingsInput::fromNode($node);
        $input->nodeName = $data->nodeName ?? $input->nodeName;
        $input->dynamicNodeName = $data->dynamicNodeName ?? $input->dynamicNodeName;
        $input->visible = $data->visible ?? $input->visible;
        $input->hideChildren = $data->hideChildren ?? $input->hideChildren;
        $input->locked = $data->locked ?? $input->locked;
        $input->shadow = $data->shadow ?? $input->shadow;
        $input->home = $data->home ?? $input->home;
        $input->childrenOrder = $data->childrenOrder ?? $input->childrenOrder;
        $input->childrenOrderDirection = $data->childrenOrderDirection ?? $input->childrenOrderDirection;
        $input->ttl = $data->ttl ?? $input->ttl;

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeUpdater->check($actor, $node, $input),
            function () use ($actor, $node, $input): AdminNode {
                $node = $this->nodeUpdater->update($actor, $node, $input);

                return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
            },
        );
    }
}
