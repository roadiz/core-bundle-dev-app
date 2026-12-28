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

/**
 * Deletes the redirections of the `Redirection` listing (`delete`) through RedirectionManager::delete(), as the
 * back-office bulk deletion.
 *
 * @extends AbstractDeleteBulkAction<Redirection>
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class RedirectionDeleteBulkAction extends AbstractDeleteBulkAction
{
    public function __construct(
        private RedirectionManager $redirectionManager,
        TransactionRunner $transactionRunner,
        ActorAuthorizationChecker $authorizationChecker,
        private AdminRedirectionRepository $redirectionRepository,
    ) {
        parent::__construct($transactionRunner, $authorizationChecker);
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Redirection::class;
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return $this->granted($actor, RedirectionVoter::READ, $this->redirectionRepository->findByIds($ids));
    }

    #[\Override]
    protected function checkDelete(Actor $actor, object $item): CheckResult
    {
        return $this->redirectionManager->checkDelete($actor, $item);
    }

    #[\Override]
    protected function delete(Actor $actor, object $item): void
    {
        $this->redirectionManager->delete($actor, $item);
    }
}
