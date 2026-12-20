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
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Deletes answers of the `CustomFormAnswer` listing (`delete`) through CustomFormManager::deleteAnswer(), with their
 * values and attachments: CustomFormAnswerVoter::DELETE_ANSWERS on the custom form of each answer, then DELETE on it.
 *
 * @experimental the contract may still change
 */
final readonly class CustomFormAnswerDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private CustomFormManager $customFormManager,
        private TransactionRunner $transactionRunner,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminCustomFormAnswerRepository $answerRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return CustomFormAnswer::class;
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
            $this->answerRepository->findByIds($ids),
            fn (CustomFormAnswer $answer) => $this->authorizationChecker->isGranted($actor, CustomFormAnswerVoter::READ, $answer),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof CustomFormAnswer);
        if (!$this->authorizationChecker->isGranted($actor, CustomFormAnswerVoter::DELETE_ANSWERS, $item->getCustomForm())) {
            return false;
        }
        try {
            $this->customFormManager->checkDeleteAnswer($actor, $item);
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $changes = [];
        foreach (self::answers($items) as $answer) {
            $changes = [...$changes, ...$this->customFormManager->checkDeleteAnswer($actor, $answer)->changes];
        }

        return new CheckResult(changes: $changes);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items): void {
            foreach (self::answers($items) as $answer) {
                $this->customFormManager->deleteAnswer($actor, $answer);
            }
        });
    }

    /**
     * @param list<object> $items
     *
     * @return list<CustomFormAnswer>
     */
    private static function answers(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof CustomFormAnswer ? $item : throw new \LogicException('Not a custom form answer.'), $items);
    }
}
