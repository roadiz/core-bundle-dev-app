<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AddressEffects;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\EventSubscriber\NodeNameSubscriber;
use RZ\Roadiz\CoreBundle\Node\NodeNamePolicyInterface;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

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
        private AddressEffects $addressEffects,
        private NodeNameSubscriber $nodeNameSubscriber,
        private NodeNamePolicyInterface $nodeNamePolicy,
        private TranslatorInterface $translator,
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
            function () use ($actor, $source, $input): AdminNodeSource {
                $nodeName = null;
                // Checked first, for the title it saves, when the node name follows it.
                if ($source->getNode()->isDynamicNodeName() && $source->getTranslation()->isDefaultTranslation()) {
                    $check = $this->nodesSourcesUpdater->check($actor, $source, $input);
                    $check->throwIfInvalid($input);
                    [$nodeName] = $this->newNodeName($source, $check);
                }
                [$source, $effects] = $this->addressEffects->apply(
                    $source->getNode(),
                    null !== $nodeName ? ['nodeName' => $nodeName] : [],
                    fn (): NodesSources => $this->nodesSourcesUpdater->update($actor, $source, $input),
                );

                return $this->normalizer->source($source, $effects);
            },
            function (CheckResult $check) use ($source): array {
                [$nodeName, $suffixed] = $this->newNodeName($source, $check);

                return [
                    'addressEffects' => $this->addressEffects->preview($source->getNode(), null !== $nodeName ? ['nodeName' => $nodeName] : []),
                    'warnings' => [
                        ...$check->warnings,
                        ...$suffixed ? [$this->translator->trans('node_source.node_name.already_used.unique_suffix')] : [],
                    ],
                ];
            },
        );
    }

    /**
     * The name saving these changes gives to the node (NodeNameSubscriber), null when it keeps its name, and
     * whether it has a unique suffix, another one being drawn on save.
     *
     * @return array{string|null, bool}
     */
    private function newNodeName(NodesSources $source, CheckResult $check): array
    {
        if ([] === $check->changes) {
            return [null, false];
        }
        $title = $source->getTitle();
        $change = $check->changes[\sprintf('nodes/%s/sources/%s/title', $source->getNode()->getId(), $source->getTranslation()->getLocale())] ?? null;
        // The naming policy reads the title on the node-source: set it for this call only.
        try {
            if (null !== $change) {
                $source->setTitle($change['to']);
            }
            $nodeName = $this->nodeNameSubscriber->getNewNodeName($source);

            return [$nodeName, null !== $nodeName && $nodeName !== $this->nodeNamePolicy->getCanonicalNodeName($source)];
        } finally {
            $source->setTitle($title);
        }
    }
}
