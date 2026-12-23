<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AddressEffects;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSettingsInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\NodeSettingsInput;
use RZ\Roadiz\CoreBundle\Node\NodeUpdater;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `PATCH /api/admin/nodes/{id}`: NodeUpdater, which votes each changed setting, and replaces the stack types in the
 * same transaction, 200 with the node. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeSettingsInput, AdminNode|JsonResponse>
 *
 * @internal
 */
final readonly class NodeSettingsProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUpdater $nodeUpdater,
        private TransactionRunner $transactionRunner,
        private AdminNodeNormalizer $normalizer,
        private AddressEffects $addressEffects,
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
        /** @var list<string>|null $stackTypes validated */
        $stackTypes = $data->stackTypes;

        return AdminDryRun::run(
            $context,
            fn () => $this->check($actor, $node, $input, $stackTypes),
            function () use ($actor, $node, $input, $stackTypes): AdminNode {
                // Checked first: a refusal leaves the transaction unopened.
                $check = $this->check($actor, $node, $input, $stackTypes);
                $check->throwIfInvalid($input);
                [$node, $effects] = $this->addressEffects->apply($node, self::pathChanges($node, $check), fn (): Node => $this->transactionRunner->run(function () use ($actor, $node, $input, $stackTypes): Node {
                    $node = $this->nodeUpdater->update($actor, $node, $input);

                    return null !== $stackTypes ? $this->nodeUpdater->setStackTypes($actor, $node, $stackTypes) : $node;
                }));

                return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null), addressEffects: $effects);
            },
            fn (CheckResult $check) => ['addressEffects' => $this->addressEffects->preview($node, self::pathChanges($node, $check))],
        );
    }

    /**
     * The changed settings that paths are made of.
     *
     * @return array{nodeName?: string, visible?: bool, home?: bool, shadow?: bool}
     */
    private static function pathChanges(Node $node, CheckResult $check): array
    {
        $changes = [];
        foreach (['nodeName', 'visible', 'home', 'shadow'] as $setting) {
            $change = $check->changes[\sprintf('nodes/%s/%s', $node->getId(), $setting)] ?? null;
            if (null !== $change) {
                $changes[$setting] = $change['to'];
            }
        }

        /* @var array{nodeName?: string, visible?: bool, home?: bool, shadow?: bool} */
        return $changes;
    }

    /**
     * @param list<string>|null $stackTypes
     */
    private function check(Actor $actor, Node $node, NodeSettingsInput $input, ?array $stackTypes): CheckResult
    {
        $settings = $this->nodeUpdater->check($actor, $node, $input);
        if (null === $stackTypes) {
            return $settings;
        }
        $stacks = $this->nodeUpdater->checkStackTypes($actor, $node, $stackTypes);

        return CheckResult::merge($settings, $stacks);
    }
}
