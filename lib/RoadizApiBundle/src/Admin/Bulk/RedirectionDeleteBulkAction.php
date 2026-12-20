<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminRedirectionRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RedirectionVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Deletes the redirections of the `Redirection` listing (`delete`) through RedirectionManager::remove(), as the
 * back-office bulk deletion.
 *
 * @experimental the contract may still change
 */
final readonly class RedirectionDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private RedirectionManager $redirectionManager,
        private TransactionRunner $transactionRunner,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminRedirectionRepository $redirectionRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Redirection::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public static function getNames(): array
    {
        return ['delete'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return [];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return array_values(array_filter(
            $this->redirectionRepository->findByIds($ids),
            fn (Redirection $redirection) => $this->authorizationChecker->isGranted($actor, RedirectionVoter::READ, $redirection),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof Redirection);
        try {
            $this->redirectionManager->checkRemoval($actor, $item);
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $changes = [];
        foreach (self::redirections($items) as $redirection) {
            $changes = [...$changes, ...$this->redirectionManager->checkRemoval($actor, $redirection)->changes];
        }

        return new CheckResult(changes: $changes);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items): void {
            foreach (self::redirections($items) as $redirection) {
                $this->redirectionManager->remove($actor, $redirection);
            }
        });
    }

    /**
     * @param list<object> $items
     *
     * @return list<Redirection>
     */
    private static function redirections(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Redirection ? $item : throw new \LogicException('Not a redirection.'), $items);
    }
}
