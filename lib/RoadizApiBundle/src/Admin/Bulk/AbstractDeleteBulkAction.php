<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Optional base of a `delete` bulk action whose Core manager deletes items one by one, all in one transaction. The
 * action keeps its rights in its own file: the read attribute it votes in findReadable(), and the manager calls, which
 * vote the deletion.
 *
 * @template T of object
 *
 * @experimental the contract may still change
 */
abstract readonly class AbstractDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private TransactionRunner $transactionRunner,
        protected ActorAuthorizationChecker $authorizationChecker,
    ) {
    }

    /**
     * What delete() would change. Never writes.
     *
     * @param T $item
     *
     * @throws AccessDeniedException when the actor may not delete the item
     */
    abstract protected function checkDelete(Actor $actor, object $item): CheckResult;

    /**
     * @param T $item
     */
    abstract protected function delete(Actor $actor, object $item): void;

    /**
     * @return class-string<T>
     */
    #[\Override]
    abstract public static function getResourceClass(): string;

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
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        try {
            return $this->checkDelete($actor, self::item($item))->isValid();
        } catch (AccessDeniedException) {
            return false;
        }
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        return CheckResult::merge(...array_map(
            fn (object $item) => $this->checkDelete($actor, $item),
            array_map(self::item(...), $items),
        ));
    }

    /**
     * @param list<object>         $items
     * @param array<string, mixed> $parameters
     */
    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items): void {
            foreach (array_map(self::item(...), $items) as $item) {
                $this->delete($actor, $item);
            }
        });
    }

    /**
     * @param list<T> $items
     *
     * @return list<T> the items the actor is granted `$attribute` on
     */
    protected function granted(Actor $actor, string $attribute, array $items): array
    {
        return array_values(array_filter(
            $items,
            fn (object $item) => $this->authorizationChecker->isGranted($actor, $attribute, $item),
        ));
    }

    /**
     * @return T
     */
    private static function item(object $item): object
    {
        $class = static::getResourceClass();

        return $item instanceof $class ? $item : throw new \LogicException(\sprintf('Not a %s.', $class));
    }
}
