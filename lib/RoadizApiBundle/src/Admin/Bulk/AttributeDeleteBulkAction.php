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
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Deletes the attributes of the `Attribute` listing (`delete`) through AttributeManager::delete(), as the back-office
 * bulk deletion (AttributeVoter::DELETE): node values are deleted with each attribute, a warning counts them.
 *
 * @experimental the contract may still change
 */
final readonly class AttributeDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private AttributeManager $attributeManager,
        private TransactionRunner $transactionRunner,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminAttributeRepository $attributeRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Attribute::class;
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
            $this->attributeRepository->findByIds($ids),
            fn (Attribute $attribute) => $this->authorizationChecker->isGranted($actor, AttributeVoter::READ, $attribute),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof Attribute);
        try {
            return $this->attributeManager->checkDelete($actor, $item)->isValid();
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
        foreach (self::attributes($items) as $attribute) {
            $check = $this->attributeManager->checkDelete($actor, $attribute);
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
            foreach (self::attributes($items) as $attribute) {
                $this->attributeManager->delete($actor, $attribute);
            }
        });
    }

    /**
     * @param list<object> $items
     *
     * @return list<Attribute>
     */
    private static function attributes(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Attribute ? $item : throw new \LogicException('Not a attribute.'), $items);
    }
}
