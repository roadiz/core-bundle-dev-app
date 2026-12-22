<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminAttributeRepository;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;

/**
 * Deletes the attributes of the `Attribute` listing (`delete`) through AttributeManager::delete(), as the back-office
 * bulk deletion (AttributeVoter::DELETE): node values are deleted with each attribute, a warning counts them.
 *
 * @extends AbstractDeleteBulkAction<Attribute>
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class AttributeDeleteBulkAction extends AbstractDeleteBulkAction
{
    public function __construct(
        private AttributeManager $attributeManager,
        TransactionRunner $transactionRunner,
        ActorAuthorizationChecker $authorizationChecker,
        private AdminAttributeRepository $attributeRepository,
    ) {
        parent::__construct($transactionRunner, $authorizationChecker);
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Attribute::class;
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return $this->granted($actor, AttributeVoter::READ, $this->attributeRepository->findByIds($ids));
    }

    #[\Override]
    protected function checkDelete(Actor $actor, object $item): CheckResult
    {
        return $this->attributeManager->checkDelete($actor, $item);
    }

    #[\Override]
    protected function delete(Actor $actor, object $item): void
    {
        $this->attributeManager->delete($actor, $item);
    }
}
