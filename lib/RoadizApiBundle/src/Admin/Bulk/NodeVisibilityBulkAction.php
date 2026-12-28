<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\NodeUpdater;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Shows (`show`) or hides (`hide`) the nodes of the `Node` listing, through NodeUpdater, as the back-office
 * visibility toggle: each node needs NodeVoter::EDIT_STATUS. Nodes already in this visibility are granted but left
 * unchanged.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class NodeVisibilityBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private NodeUpdater $nodeUpdater,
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
        return ['show', 'hide'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return ['visible' => 'show' === $name];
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
            $this->nodeUpdater->checkMany($actor, [$item], self::visible($parameters));
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        return $this->nodeUpdater->checkMany($actor, self::nodes($items), self::visible($parameters));
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->nodeUpdater->applyMany($actor, self::nodes($items), self::visible($parameters));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function visible(array $parameters): bool
    {
        return true === ($parameters['visible'] ?? null);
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
