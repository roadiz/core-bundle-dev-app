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
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Deletes the custom forms of the `CustomForm` listing (`delete`) through CustomFormManager::delete(), as the
 * back-office bulk deletion (CustomFormVoter::DELETE, and CustomFormAnswerVoter::DELETE_ANSWERS for a custom form with
 * answers): fields, answers and attachments are deleted with it, warnings count them and the nodes losing it.
 *
 * @experimental the contract may still change
 */
final readonly class CustomFormDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private CustomFormManager $customFormManager,
        private TransactionRunner $transactionRunner,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminCustomFormRepository $customFormRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return CustomForm::class;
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
            $this->customFormRepository->findByIds($ids),
            fn (CustomForm $customForm) => $this->authorizationChecker->isGranted($actor, CustomFormVoter::READ, $customForm),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof CustomForm);
        try {
            return $this->customFormManager->checkDelete($actor, $item)->isValid();
        } catch (AccessDeniedException) {
            return false;
        }
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        foreach (self::customForms($items) as $customForm) {
            $check = $this->customFormManager->checkDelete($actor, $customForm);
            $violations->addAll($check->violations);
            $changes = [...$changes, ...$check->changes];
            $warnings = [...$warnings, ...$check->warnings];
        }

        return new CheckResult($violations, $changes, $warnings);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items): void {
            foreach (self::customForms($items) as $customForm) {
                $this->customFormManager->delete($actor, $customForm);
            }
        });
    }

    /**
     * @param list<object> $items
     *
     * @return list<CustomForm>
     */
    private static function customForms(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof CustomForm ? $item : throw new \LogicException('Not a custom form.'), $items);
    }
}
