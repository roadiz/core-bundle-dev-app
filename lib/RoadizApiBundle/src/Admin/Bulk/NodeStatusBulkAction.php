<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\NodeStatusTransitioner;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Node workflow transitions on the nodes of the `Node` listing, through NodeStatusTransitioner, as the back-office
 * bulk status and delete actions: `delete` also moves descendants to the trash (each one voted), other transitions
 * only change the selected nodes. Nodes where the transition is not enabled (current status, locked node) are
 * granted but left unchanged.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class NodeStatusBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private NodeStatusTransitioner $transitioner,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public static function getNames(): array
    {
        return ['publish', 'reject', 'review', 'archive', 'unarchive', 'delete', 'undelete'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return ['transition' => $name, 'recursive' => 'delete' === $name];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return array_values(array_filter(
            $this->nodeRepository->findByIds($ids),
            fn (Node $node) => $this->authorizationChecker->isGranted($actor, NodeVoter::READ, $node),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof Node);
        try {
            $this->transitioner->checkMany($actor, [$item], ...self::transition($parameters));
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        return $this->transitioner->checkMany($actor, self::nodes($items), ...self::transition($parameters));
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transitioner->applyMany($actor, self::nodes($items), ...self::transition($parameters));
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array{string, bool} transition and recursive
     */
    private static function transition(array $parameters): array
    {
        $transition = $parameters['transition'] ?? null;
        \assert(\is_string($transition));

        return [$transition, true === ($parameters['recursive'] ?? null)];
    }

    /**
     * @param list<object> $items
     *
     * @return list<Node>
     */
    private static function nodes(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Node ? $item : throw new \LogicException('Not a node.'), $items);
    }
}
