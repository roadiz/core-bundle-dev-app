<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\View;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingFilter;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\ApiBundle\Signal\SignalInboxProducer;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Creates, redefines and deletes saved views on behalf of an actor (ViewVoter).
 *
 * The filters of a view must be filters of its listing (AdminListingInterface::getFilters()), shaped as query
 * parameters (a string, a list of strings, or a map of strings for `dateRange` and `map`): an unknown filter is a
 * violation, whereas a collection ignores it. `page`, `itemsPerPage` and `dryRun` are dropped. The listing is then
 * counted for the actor: a filter it refuses (400), or that references an item the actor cannot read (404), is a
 * violation. Filters are stored sorted by name, scalars as strings, so that a view replays as a query string.
 * A user owns at most MAX_VIEWS_PER_USER views: creating another one is a violation.
 *
 * @internal
 */
final readonly class ViewManager
{
    /** Maximum size, in bytes, of the JSON encoded filters of a view. */
    public const int MAX_FILTERS_SIZE = 4096;
    /** Maximum size, in bytes, of the JSON encoded display settings of a view. */
    public const int MAX_DISPLAY_SIZE = 16384;
    /** Maximum number of views a user owns, personal and shared: each one may carry a scheduled signal. */
    public const int MAX_VIEWS_PER_USER = 50;
    private const array DROPPED_PARAMETERS = ['page', 'itemsPerPage', 'dryRun'];

    public function __construct(
        private ManagerRegistry $managerRegistry,
        private AdminListingRegistry $listings,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private ValidatorInterface $validator,
        private InboxManager $inboxManager,
        private ViewRepository $viewRepository,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create this view (ViewVoter::CREATE)
     */
    public function checkCreate(Actor $actor, ViewInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::CREATE, $input);
        $owner = $actor->token?->getUser();
        // ponytail: soft cap, concurrent creations may exceed it by a few views; a lock per owner if it matters.
        if ($owner instanceof User && $this->viewRepository->countByOwner($owner) >= self::MAX_VIEWS_PER_USER) {
            return new CheckResult(new ConstraintViolationList([
                self::violation($input, '', \sprintf('You already own %d views, the maximum: delete one first.', self::MAX_VIEWS_PER_USER)),
            ]));
        }
        [$violations, $filters] = $this->validate($actor, $input);

        return new CheckResult($violations, self::changes('views/new', null, $input, $filters));
    }

    /**
     * Creates a view owned by the actor.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create this view
     * @throws ValidationFailedException when the definition or its filters are invalid
     */
    public function create(Actor $actor, ViewInput $input): View
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkCreate($actor, $input);
        $result->throwIfInvalid($input);
        $owner = $actor->token?->getUser();
        if (!$owner instanceof User) {
            throw new \LogicException('A view is created by a user.');
        }

        return $this->transactionRunner->run(function () use ($owner, $input): View {
            $view = new View($owner);
            $this->define($view, $input);
            $manager = $this->manager();
            $manager->persist($view);
            $manager->flush();

            return $view;
        });
    }

    /**
     * The new definition must also be creatable by the actor (ViewVoter::CREATE): sharing a view needs
     * ROLE_ACCESS_SHARED_VIEWS, and its listing must be granted.
     *
     * @throws AccessDeniedException when the actor may not edit the view, or not define it this way
     */
    public function checkUpdate(Actor $actor, View $view, ViewInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::EDIT, $view);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::CREATE, $input);
        [$violations, $filters] = $this->validate($actor, $input);

        return new CheckResult($violations, self::changes('views/'.$view->getId(), $view, $input, $filters));
    }

    /**
     * Replaces the definition of the view (its owner is kept).
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the view, or not define it this way
     * @throws ValidationFailedException when the definition or its filters are invalid
     */
    public function update(Actor $actor, View $view, ViewInput $input): View
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkUpdate($actor, $view, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($view, $input): View {
            $this->define($view, $input);
            $this->manager()->flush();

            return $view;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not delete the view
     */
    public function checkDelete(Actor $actor, View $view): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::DELETE, $view);

        return new CheckResult(changes: ['views/'.$view->getId() => ['from' => $view->getName(), 'to' => null]]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the view
     */
    public function delete(Actor $actor, View $view): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $view);

        $this->transactionRunner->run(function () use ($view): void {
            // Its signal goes with it (foreign key), and the inbox entries it raised.
            $this->inboxManager->removeForSource(SignalInboxProducer::TYPE, $view);
            $manager = $this->manager();
            $manager->remove($view);
            $manager->flush();
        });
    }

    /**
     * Number of items of the view's listing the actor may read (no vote on the view itself).
     *
     * @return int|null null when the listing is no longer registered, is not granted to the actor, or refuses the
     *                  filters for the actor (e.g. a parent node out of their chroot, too many records)
     */
    public function count(Actor $actor, View $view): ?int
    {
        $listing = $this->listings->get($view->getResourceClass(), $view->getOperation());
        if (null === $listing || !$listing->isGranted($actor)) {
            return null;
        }
        try {
            return $listing->count($actor, $view->getFilters());
        } catch (BadRequestHttpException|NotFoundHttpException|UnprocessableEntityHttpException) {
            return null;
        }
    }

    private function define(View $view, ViewInput $input): void
    {
        $view->define(
            trim($input->name),
            '' !== trim($input->description ?? '') ? $input->description : null,
            $input->resourceClass,
            $input->operation,
            self::normalizeFilters($this->listings->get($input->resourceClass, $input->operation)?->getFilters() ?? [], $input->filters)[0],
            $input->shared,
            $input->display,
        );
    }

    /**
     * @return array{ConstraintViolationListInterface, array<string, string|array<string>>} violations and normalized filters
     */
    private function validate(Actor $actor, ViewInput $input): array
    {
        $violations = $this->validator->validate($input);
        $listing = $this->listings->get($input->resourceClass, $input->operation);
        if (null === $listing) {
            $violations->add(self::violation($input, 'resourceClass', 'No listing is registered for this resource class and operation, see /api/admin/listings.'));

            return [$violations, []];
        }

        [$filters, $errors] = self::normalizeFilters($listing->getFilters(), $input->filters);
        foreach ($errors as $path => $message) {
            $violations->add(self::violation($input, $path, $message));
        }
        $size = \strlen(self::encode($filters));
        if ($size > self::MAX_FILTERS_SIZE) {
            $violations->add(self::violation($input, 'filters', \sprintf('The filters take %d bytes, more than the maximum of %d bytes.', $size, self::MAX_FILTERS_SIZE)));
        }
        if (null !== $input->display) {
            if ([] !== $input->display && array_is_list($input->display)) {
                $violations->add(self::violation($input, 'display', 'This value should be a JSON object.'));
            }
            $size = \strlen(self::encode($input->display));
            if ($size > self::MAX_DISPLAY_SIZE) {
                $violations->add(self::violation($input, 'display', \sprintf('The display settings take %d bytes, more than the maximum of %d bytes.', $size, self::MAX_DISPLAY_SIZE)));
            }
        }
        if (0 !== $violations->count()) {
            return [$violations, $filters];
        }

        // Evaluated once for the actor: invalid values and items out of the actor's reach are refused now.
        try {
            $listing->count($actor, $filters);
        } catch (BadRequestHttpException|UnprocessableEntityHttpException $exception) {
            $violations->add(self::violation($input, 'filters', $exception->getMessage()));
        } catch (NotFoundHttpException) {
            $violations->add(self::violation($input, 'filters', 'A filter references an item that does not exist or that you cannot read.'));
        }

        return [$violations, $filters];
    }

    /**
     * @param list<AdminListingFilter> $declared
     * @param array<mixed>             $input
     *
     * @return array{array<string, string|array<string>>, array<string, string>} normalized filters, sorted by name, and errors by property path
     */
    private static function normalizeFilters(array $declared, array $input): array
    {
        $declared = array_column(array_map(fn (AdminListingFilter $filter) => ['name' => $filter->name, 'filter' => $filter], $declared), 'filter', 'name');
        $filters = [];
        $errors = [];
        foreach ($input as $name => $value) {
            $name = (string) $name;
            if (\in_array($name, self::DROPPED_PARAMETERS, true) || [] === $value || null === $value) {
                continue;
            }
            $filter = $declared[$name] ?? null;
            if (null === $filter) {
                $errors['filters['.$name.']'] = \sprintf('This listing has no "%s" filter.', $name);
                continue;
            }
            $normalized = self::normalizeFilter($filter, $value);
            if (null === $normalized) {
                $errors['filters['.$name.']'] = \sprintf('This value does not fit a "%s" filter.', $filter->type);
                continue;
            }
            $filters[$name] = $normalized;
        }
        foreach ($declared as $name => $filter) {
            if ($filter->required && !isset($filters[$name])) {
                $errors['filters['.$name.']'] = 'This filter is required.';
            }
        }
        ksort($filters, \SORT_STRING);

        return [$filters, $errors];
    }

    /**
     * @return string|array<string>|null null when the value has not the shape of the filter type
     */
    private static function normalizeFilter(AdminListingFilter $filter, mixed $value): string|array|null
    {
        switch ($filter->type) {
            case 'strings':
            case 'ids':
            case 'enums':
                if (!\is_array($value)) {
                    $value = [$value];
                }

                return array_is_list($value) ? self::strings($value) : null;
            case 'dateRange':
            case 'map':
                $keys = 'dateRange' === $filter->type ? ['after', 'before'] : $filter->values;
                if (!\is_array($value) || array_is_list($value) || ([] !== $keys && [] !== array_diff(array_keys($value), $keys))) {
                    return null;
                }

                return self::strings($value);
            default:
                return self::scalar($value);
        }
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string>|null
     */
    private static function strings(array $values): ?array
    {
        $strings = array_map(self::scalar(...), $values);

        return \in_array(null, $strings, true) ? null : $strings;
    }

    private static function scalar(mixed $value): ?string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value), \is_float($value) => (string) $value,
            default => null,
        };
    }

    /**
     * @param array<string, string|array<string>> $filters
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private static function changes(string $path, ?View $view, ViewInput $input, array $filters): array
    {
        $changes = [];
        foreach ([
            'name' => [$view?->getName(), trim($input->name)],
            'description' => [$view?->getDescription(), '' !== trim($input->description ?? '') ? $input->description : null],
            'resourceClass' => [$view?->getResourceClass(), $input->resourceClass],
            'operation' => [$view?->getOperation(), $input->operation],
            'filters' => [$view?->getFilters(), $filters],
            'shared' => [$view?->isShared(), $input->shared],
            'display' => [$view?->getDisplay(), $input->display],
        ] as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[$path.'/'.$field] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }

    private static function violation(ViewInput $input, string $path, string $message): ConstraintViolation
    {
        return new ConstraintViolation($message, null, [], $input, $path, null);
    }

    /**
     * @param array<mixed> $value
     */
    private static function encode(array $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(View::class)
            ?? throw new \LogicException('No entity manager for views.');
    }
}
