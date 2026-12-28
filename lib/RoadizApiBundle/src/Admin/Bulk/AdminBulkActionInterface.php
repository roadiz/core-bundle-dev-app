<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Bulk actions on the items of an administration listing (`POST /api/admin/{listing}/bulk/{action}`), run by
 * AdminBulkProcessor: the processor selects the items (ids, or listing filters), votes each one with isGranted(),
 * then calls check() (dry run) or apply() with the granted items only.
 *
 * An action wraps an application service of Core (check + apply for an Actor): it never re-implements its business
 * rules, and every method votes for the given actor, never for the security token of the request.
 *
 * @experimental the contract may still change
 */
#[AutoconfigureTag]
interface AdminBulkActionInterface
{
    /**
     * @return class-string resource class of the listing the actions apply to (see AdminListingInterface)
     */
    public static function getResourceClass(): string;

    /**
     * Operation of the listing the actions apply to, null for the main collection of the class.
     */
    public static function getOperation(): ?string;

    /**
     * @return list<string> action names (snake_case), unique for the listing
     */
    public static function getNames(): array;

    /**
     * Validates the action parameters once per request, and resolves them (entities…) for the other methods.
     *
     * @param array<string, mixed> $parameters `parameters` of the request body
     *
     * @return array<string, mixed>
     *
     * @throws UnprocessableEntityHttpException when a parameter is missing or invalid
     * @throws NotFoundHttpException            when a parameter references an entity the actor cannot read
     * @throws AccessDeniedException            when the actor may not use a parameter (e.g. a target folder)
     */
    public function resolveParameters(Actor $actor, string $name, array $parameters): array;

    /**
     * Items of the listing with these ids that the actor may read (as the item endpoint), whatever the listing filters.
     *
     * @param non-empty-list<int|string> $ids typed after the Doctrine identifier of the items: integers, or RFC 4122
     *                                        strings for a UUID
     *
     * @return list<object>
     */
    public function findReadable(Actor $actor, array $ids): array;

    /**
     * Whether the actor may run the action on this readable item.
     *
     * @param array<string, mixed> $parameters resolved parameters
     */
    public function isGranted(Actor $actor, object $item, array $parameters): bool;

    /**
     * What apply() would change on these granted items. Never writes. Violations refuse the whole run (422), dry run
     * included: e.g. a rule on the selection as a whole, which isGranted() cannot see item by item.
     *
     * @param list<object>         $items
     * @param array<string, mixed> $parameters resolved parameters
     */
    public function check(Actor $actor, array $items, array $parameters): CheckResult;

    /**
     * Runs the action on these granted items, in one transaction.
     *
     * @param non-empty-list<object> $items
     * @param array<string, mixed>   $parameters resolved parameters
     */
    public function apply(Actor $actor, array $items, array $parameters): void;
}
