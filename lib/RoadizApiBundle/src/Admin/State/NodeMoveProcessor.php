<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AddressEffects;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeMove;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeMoveInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\NodeMoverService;
use RZ\Roadiz\CoreBundle\Repository\RedirectionRepository;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/nodes/{id}/move`: NodeMoverService, 200 with the node and the redirections from its former paths.
 * An unreadable parent or sibling is a 404. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeMoveInput, AdminNodeMove|JsonResponse>
 *
 * @internal
 */
final readonly class NodeMoveProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeMoverService $nodeMover,
        private AdminNodeReferences $nodeReferences,
        private AdminNodeNormalizer $normalizer,
        private RedirectionRepository $redirectionRepository,
        private AddressEffects $addressEffects,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNodeMove|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminNodeMoveInput || !$previous instanceof AdminNode) {
            throw new \LogicException(\sprintf('Expected %s on a node.', AdminNodeMoveInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $previous->getEntity();
        $input = new LeafMoveInput(
            match ($data->parent) {
                AdminNodeMoveInput::CURRENT_PARENT => $node->getParent(),
                null => null,
                default => $this->nodeReferences->get($data->parent),
            },
            $data->position,
            null !== $data->after ? $this->nodeReferences->get($data->after) : null,
            null !== $data->before ? $this->nodeReferences->get($data->before) : null,
        );

        $pathChanges = $node->getParent() !== $input->parent ? ['parent' => $input->parent?->getId()] : [];

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeMover->check($actor, $node, $input),
            function () use ($actor, $node, $input, $pathChanges): AdminNodeMove {
                // Checked first: only a valid move has effects to plan.
                $this->nodeMover->check($actor, $node, $input)->throwIfInvalid($node);
                [$result, $effects] = $this->addressEffects->apply($node, $pathChanges, fn () => $this->nodeMover->moveAndReport($actor, $node, $input));
                // Only the redirections now pointing to the moved node: a hand-made redirection on a previous path is not
                // part of the move.
                $redirections = array_values(array_filter(
                    $this->redirectionRepository->findByQueries(array_values($result->previousPaths)),
                    static fn (Redirection $redirection): bool => $redirection->getRedirectNodeSource()?->getNode() === $result->node,
                ));

                return new AdminNodeMove(
                    $this->normalizer->toResource($result->node, true, null, $this->normalizer->ancestors($result->node, null)),
                    array_map(static fn (Redirection $redirection): array => [
                        'id' => $redirection->getId(),
                        'query' => $redirection->getQuery(),
                        'type' => $redirection->getType(),
                        'nodeSourceId' => $redirection->getRedirectNodeSource()?->getId(),
                    ], $redirections),
                    $effects,
                );
            },
            fn () => ['addressEffects' => $this->addressEffects->preview($node, $pathChanges)],
        );
    }
}
