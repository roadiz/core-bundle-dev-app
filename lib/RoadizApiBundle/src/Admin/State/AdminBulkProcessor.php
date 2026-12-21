<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Bulk\AdminBulkActionInterface;
use RZ\Roadiz\ApiBundle\Admin\Bulk\AdminBulkInput;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingFilters;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminBulkResult;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `POST /api/admin/{listing}/bulk/{action}`: runs a bulk action (AdminBulkActionInterface) on items of the listing
 * declared by the operation (`extraProperties.roadiz_api.listing`), for the actor of the request.
 *
 * The listing must be granted (403). Items are selected by `ids` (each one readable as its item endpoint, else
 * counted as refused without its id) or by `filters` (declared by the listing, every item it lists for the actor,
 * chroot included); more than MAX_ITEMS items is a 422. Each selected item is voted by the action: only granted
 * items are checked, then changed unless `?dryRun=1` (which a read-only token may send); a check with violations, or
 * a run the services refuse as a whole, is a 422 that changes nothing. The response never discloses an item the actor
 * cannot read.
 *
 * @implements ProcessorInterface<AdminBulkInput, AdminBulkResult>
 */
final readonly class AdminBulkProcessor implements ProcessorInterface
{
    /** Maximum number of items selected by one request. */
    public const int MAX_ITEMS = 200;

    /**
     * @param iterable<AdminBulkActionInterface> $actions
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingRegistry $listings,
        private AdminSubject $subject,
        #[AutowireIterator(AdminBulkActionInterface::class)]
        private iterable $actions,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminBulkResult
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $actor = $this->adminAuthentication->getActor();
        $listing = $this->listings->forOperation($operation);
        if (!$listing->isGranted($actor)) {
            throw new AccessDeniedHttpException('Access denied to this listing.');
        }
        $name = $uriVariables['action'] ?? null;
        $action = \is_string($name) ? $this->findAction($listing, $name) : null;
        if (null === $action || null === $name) {
            throw new NotFoundHttpException('This listing has no such bulk action.');
        }
        if (!$data instanceof AdminBulkInput) {
            throw new UnprocessableEntityHttpException('Send {"ids": […]} or {"filters": {…}}.');
        }
        $request = $context['request'] ?? null;
        $dryRun = $request instanceof Request && '1' === $request->query->get('dryRun');

        $parameters = $data->parameters ?? [];
        if (!\is_array($parameters) || ([] !== $parameters && array_is_list($parameters))) {
            throw new UnprocessableEntityHttpException('"parameters" must be an object.');
        }
        /** @var array<string, mixed> $parameters */
        $parameters = $action->resolveParameters($actor, $name, $parameters);
        [$matched, $items] = $this->select($actor, $listing, $action, $data);

        $accepted = [];
        $refusedIds = [];
        foreach ($items as $item) {
            if ($action->isGranted($actor, $item, $parameters)) {
                $accepted[] = $item;
            } else {
                $refusedIds[] = $this->subject->id($item);
            }
        }

        $check = $action->check($actor, $accepted, $parameters);
        if (\count($check->violations) > 0) {
            // Refused as a whole (e.g. a selection holding every active superadmin), dry run included.
            throw new ValidationException($check->violations);
        }
        if (!$dryRun && [] !== $accepted) {
            try {
                $action->apply($actor, $accepted, $parameters);
            } catch (ValidationFailedException $exception) {
                // Items valid one by one, not together (e.g. every active superadmin): nothing was changed.
                throw new ValidationException($exception->getViolations());
            }
        }

        return new AdminBulkResult(
            $user,
            $name,
            $dryRun,
            $matched,
            \count($accepted),
            $matched - \count($accepted),
            $refusedIds,
            $check->changes,
            $check->warnings,
        );
    }

    private function findAction(AdminListingInterface $listing, string $name): ?AdminBulkActionInterface
    {
        foreach ($this->actions as $action) {
            if (
                $action::getResourceClass() === $listing::getResourceClass()
                && $action::getOperation() === $listing::getOperation()
                && \in_array($name, $action::getNames(), true)
            ) {
                return $action;
            }
        }

        return null;
    }

    /**
     * @return array{int, list<object>} number of selected items, and the readable ones
     */
    private function select(Actor $actor, AdminListingInterface $listing, AdminBulkActionInterface $action, AdminBulkInput $input): array
    {
        if ((null === $input->ids) === (null === $input->filters)) {
            throw new UnprocessableEntityHttpException('Send either "ids" or "filters".');
        }

        if (null !== $input->ids) {
            $ids = \is_array($input->ids) && array_is_list($input->ids) ? $this->subject->parseIds($listing::getResourceClass(), $input->ids) : null;
            if (null === $ids || [] === $ids) {
                throw new UnprocessableEntityHttpException('"ids" must be a non-empty list of ids.');
            }
            $ids = array_values(array_unique($ids));
            $this->denyOverLimit(\count($ids));

            return [\count($ids), $action->findReadable($actor, $ids)];
        }

        if (!\is_array($input->filters) || ([] !== $input->filters && array_is_list($input->filters))) {
            throw new UnprocessableEntityHttpException('"filters" must be an object.');
        }
        [$filters, $errors] = AdminListingFilters::normalize($listing->getFilters(), $input->filters);
        if ([] !== $errors) {
            throw new UnprocessableEntityHttpException(implode(' ', array_map(fn (string $path, string $message) => $path.': '.$message, array_keys($errors), $errors)));
        }
        // Invalid values (400) and filters on unreadable items (404) are refused by the listing.
        $count = $listing->count($actor, $filters);
        $this->denyOverLimit($count);
        [$items] = $listing->page($actor, $filters, 0, self::MAX_ITEMS);

        return [$count, array_values(array_filter($items, \is_object(...)))];
    }

    private function denyOverLimit(int $count): void
    {
        if ($count > self::MAX_ITEMS) {
            throw new UnprocessableEntityHttpException(\sprintf('%d items are selected, more than the maximum of %d per request: narrow the selection.', $count, self::MAX_ITEMS));
        }
    }
}
