<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminTagReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTagsInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Node\NodeTagger;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `PUT /api/admin/nodes/{id}/tags`: NodeTagger, which votes ATTACH on each newly linked tag, 200 with the node. An
 * unreadable tag is a 404. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeTagsInput, AdminNode|JsonResponse>
 *
 * @internal
 */
final readonly class NodeTagsProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeTagger $nodeTagger,
        private AdminTagReferences $tagReferences,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminNodeTagsInput || !$previous instanceof AdminNode) {
            throw new \LogicException(\sprintf('Expected %s on a node.', AdminNodeTagsInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $previous->getEntity();
        $tags = array_map($this->tagReferences->get(...), $data->tags);

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeTagger->check($actor, $node, $tags),
            function () use ($actor, $node, $tags): AdminNode {
                $node = $this->nodeTagger->setTags($actor, $node, $tags);

                return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
            },
        );
    }
}
