<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\EntityHandler\HandlerFactory;
use RZ\Roadiz\CoreBundle\EntityHandler\NodeHandler;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Permanently removes deleted nodes, with their children and node-sources, on behalf of an actor.
 *
 * A deleted root whose subtree holds a user chroot stays in the trash: removing it would delete the chroot node.
 */
final readonly class TrashManager
{
    public function __construct(
        private AllStatusesNodeRepository $repository,
        private UserRepository $userRepository,
        private NodeOffspringResolverInterface $offspringResolver,
        private HandlerFactory $handlerFactory,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Reports how many deleted nodes the trash holds and how many would stay, without removing anything.
     * Each deleted root kept because it holds a user chroot gets a warning.
     *
     * @throws AccessDeniedException when the actor may not empty the trash
     */
    public function check(Actor $actor): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EMPTY_TRASH);

        $keptRoots = $this->findRootsHoldingAChroot();
        $keptIds = [];
        $warnings = [];
        foreach ($keptRoots as ['root' => $root, 'userIds' => $userIds]) {
            $keptIds = [...$keptIds, ...$this->offspringResolver->getAllOffspringIds($root)];
            $warnings[] = $this->translator->trans('node.%name%.%id%.stays.in.trash.as.it.holds.chroot.of.users.%users%', [
                '%name%' => $root->getNodeName(),
                '%id%' => $root->getId(),
                '%users%' => implode(', ', array_map(fn (int $id) => '#'.$id, $userIds)),
            ]);
        }

        return new CheckResult(changes: [
            'nodes/trash/count' => [
                'from' => $this->repository->countDeleted(),
                'to' => [] === $keptIds ? 0 : $this->repository->countDeleted(array_values(array_unique($keptIds))),
            ],
        ], warnings: $warnings);
    }

    /**
     * Removes up to $limit deleted root nodes (all when null), with their children, in one transaction.
     *
     * @return int the number of deleted root nodes removed
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not empty the trash
     */
    public function emptyTrash(Actor $actor, ?int $limit = null): int
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EMPTY_TRASH);

        return $this->transactionRunner->run(function () use ($actor, $limit): int {
            $roots = $this->repository->findDeletedRoots($limit, array_keys($this->findRootsHoldingAChroot()));
            foreach ($roots as $node) {
                /** @var NodeHandler $handler */
                $handler = $this->handlerFactory->getHandler($node);
                $handler->removeWithChildrenAndAssociations();
            }
            if ([] !== $roots) {
                $this->logger->info(
                    $this->translator->trans('node.trash.emptied'),
                    $actor->isSystem() ? ['username' => 'system'] : [],
                );
            }

            return \count($roots);
        });
    }

    /**
     * Walks up from each user chroot to the deleted roots whose subtree holds it, roots nested in a deleted
     * subtree included.
     *
     * @return array<int|string, array{root: Node, userIds: list<int>}> keyed by root id
     */
    private function findRootsHoldingAChroot(): array
    {
        $roots = [];
        foreach ($this->userRepository->findChrooted() as $user) {
            for ($node = $user->getChroot(); $node instanceof Node; $node = $parent) {
                $parent = $node->getParent();
                if (!$node->isDeleted() || ($parent instanceof Node && $parent->isDeleted())) {
                    continue;
                }
                $id = $node->getId() ?? throw new \LogicException('A deleted node must have an id.');
                $roots[$id]['root'] = $node;
                $roots[$id]['userIds'][] = (int) $user->getId();
            }
        }

        return $roots;
    }
}
