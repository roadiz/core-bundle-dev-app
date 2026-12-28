<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminCustomFormAnswerRepository;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;

/**
 * Deletes answers of the `CustomFormAnswer` listing (`delete`) through CustomFormManager::deleteAnswer(), with their
 * values and attachments: CustomFormAnswerVoter::DELETE_ANSWERS on the custom form of each answer, then DELETE on it.
 *
 * @extends AbstractDeleteBulkAction<CustomFormAnswer>
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class CustomFormAnswerDeleteBulkAction extends AbstractDeleteBulkAction
{
    public function __construct(
        private CustomFormManager $customFormManager,
        TransactionRunner $transactionRunner,
        ActorAuthorizationChecker $authorizationChecker,
        private AdminCustomFormAnswerRepository $answerRepository,
    ) {
        parent::__construct($transactionRunner, $authorizationChecker);
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return CustomFormAnswer::class;
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return $this->granted($actor, CustomFormAnswerVoter::READ, $this->answerRepository->findByIds($ids));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof CustomFormAnswer);

        return $this->authorizationChecker->isGranted($actor, CustomFormAnswerVoter::DELETE_ANSWERS, $item->getCustomForm())
            && parent::isGranted($actor, $item, $parameters);
    }

    #[\Override]
    protected function checkDelete(Actor $actor, object $item): CheckResult
    {
        return $this->customFormManager->checkDeleteAnswer($actor, $item);
    }

    #[\Override]
    protected function delete(Actor $actor, object $item): void
    {
        $this->customFormManager->deleteAnswer($actor, $item);
    }
}
