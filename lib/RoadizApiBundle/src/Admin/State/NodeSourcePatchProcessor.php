<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `PATCH /api/admin/nodes/{id}/sources/{locale}`: the base fields (NodesSourcesInput::BASE_FIELDS) at the top of the
 * merge-patch and the node-type fields in `fields`, as the item reads them, other properties ignored. NodesSourcesUpdater
 * votes, validates (`required`, field rules, universal fields), saves and logs; 200 with the node-source. See
 * AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeSource, AdminNodeSource|JsonResponse>
 *
 * @internal
 */
final readonly class NodeSourcePatchProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodesSourcesUpdater $nodesSourcesUpdater,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNodeSource|JsonResponse
    {
        if (!$data instanceof AdminNodeSource) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNodeSource::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $source = $data->getEntity();
        $patch = AdminMergePatch::body($context['request'] ?? null);
        $fields = $patch['fields'] ?? [];
        if (!\is_array($fields) || ([] !== $fields && array_is_list($fields))) {
            throw new BadRequestHttpException('`fields` must be a JSON object.');
        }
        /** @var array<string, mixed> $fields */
        if ([] !== $misplaced = array_intersect_key($fields, array_flip(NodesSourcesInput::BASE_FIELDS))) {
            throw new BadRequestHttpException(\sprintf('`fields` only holds node-type fields; send %s at the top level.', implode(', ', array_keys($misplaced))));
        }
        $input = new NodesSourcesInput([...array_intersect_key($patch, array_flip(NodesSourcesInput::BASE_FIELDS)), ...$fields]);

        return AdminDryRun::run(
            $context,
            fn () => $this->nodesSourcesUpdater->check($actor, $source, $input),
            fn () => $this->normalizer->source($this->nodesSourcesUpdater->update($actor, $source, $input)),
        );
    }
}
