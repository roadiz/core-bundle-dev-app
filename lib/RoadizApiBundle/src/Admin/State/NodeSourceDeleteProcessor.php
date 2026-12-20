<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `DELETE /api/admin/nodes/{id}/sources/{locale}`: NodesSourcesUpdater::remove() (NodeVoter::DELETE, the last
 * node-source of a node is a 422), 204. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeSource, JsonResponse|null>
 */
final readonly class NodeSourceDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodesSourcesUpdater $nodesSourcesUpdater,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        if (!$data instanceof AdminNodeSource) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNodeSource::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $source = $data->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => $this->nodesSourcesUpdater->checkRemoval($actor, $source),
            function () use ($actor, $source): null {
                $this->nodesSourcesUpdater->remove($actor, $source);

                return null;
            },
        );
    }
}
