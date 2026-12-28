<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminCustomFormRepository;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;

/**
 * Deletes the custom forms of the `CustomForm` listing (`delete`) through CustomFormManager::delete(), as the
 * back-office bulk deletion (CustomFormVoter::DELETE, and CustomFormAnswerVoter::DELETE_ANSWERS for a custom form with
 * answers): fields, answers and attachments are deleted with it, warnings count them and the nodes losing it.
 *
 * @extends AbstractDeleteBulkAction<CustomForm>
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class CustomFormDeleteBulkAction extends AbstractDeleteBulkAction
{
    public function __construct(
        private CustomFormManager $customFormManager,
        TransactionRunner $transactionRunner,
        ActorAuthorizationChecker $authorizationChecker,
        private AdminCustomFormRepository $customFormRepository,
    ) {
        parent::__construct($transactionRunner, $authorizationChecker);
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return CustomForm::class;
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return $this->granted($actor, CustomFormVoter::READ, $this->customFormRepository->findByIds($ids));
    }

    #[\Override]
    protected function checkDelete(Actor $actor, object $item): CheckResult
    {
        return $this->customFormManager->checkDelete($actor, $item);
    }

    #[\Override]
    protected function delete(Actor $actor, object $item): void
    {
        $this->customFormManager->delete($actor, $item);
    }
}
