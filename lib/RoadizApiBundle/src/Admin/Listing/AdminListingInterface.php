<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A filtered administration listing of an entity, evaluated for an explicit actor (a REST
 * collection, or any reader that is not the current request: a scheduled task, a worker),
 * listed by `GET /api/admin/listings`.
 *
 * A listing is identified by its resource class (FQCN of the listed entity, or an interface of
 * a third-party bundle) and an optional operation (variant short name in snake_case, null for
 * the main collection of the class). Two listings may not share the pair: the container does not
 * compile otherwise.
 *
 * Security contract: count() and page() only count and return the items the actor may read
 * (chroot included), filtered in the query, so that a total never reveals a hidden item. Votes go
 * through ActorAuthorizationChecker with the given actor: a listing never reads the security
 * token of the request (TokenStorage, AdminAuthentication, the global authorization checker).
 * isGranted() checks the roles the whole listing needs: without them, the listing is left out of
 * the catalogue and its collection is a 403.
 *
 * @experimental the contract may still change
 */
#[AutoconfigureTag]
interface AdminListingInterface
{
    /**
     * @return class-string listed entity class (or interface), stored as is by clients
     */
    public static function getResourceClass(): string;

    /**
     * Variant of the listing (snake_case), null for the main collection of the resource class.
     */
    public static function getOperation(): ?string;

    public function getLabel(): string;

    /**
     * What the listing lists and how its items are sorted.
     */
    public function getDescription(): string;

    /**
     * Accepted query parameters. Pagination (`page`, `itemsPerPage`) is implied.
     *
     * @return list<AdminListingFilter>
     */
    public function getFilters(): array;

    /**
     * Whether the actor may read the listing (roles, not per-item rights).
     */
    public function isGranted(Actor $actor): bool;

    /**
     * Number of items the actor may read. An invalid filter is a 400 (BadRequestHttpException),
     * a filter referencing an entity the actor cannot read a 404 (NotFoundHttpException).
     *
     * @param array<string, mixed> $filters query parameters
     */
    public function count(Actor $actor, array $filters): int;

    /**
     * One page of the items the actor may read, sorted deterministically, and their total.
     * Same errors as count().
     *
     * @param array<string, mixed> $filters query parameters
     *
     * @return array{list<object|array<string, mixed>>, int} entities, or rows each describing one entity (report variants)
     */
    public function page(Actor $actor, array $filters, int $offset, int $limit): array;

    /**
     * Identifier and label of an item returned by page(), as served by `GET /api/admin/views/{id}/items`.
     *
     * @param object|array<string, mixed> $item
     *
     * `labelLocale` is the locale of the label, null or absent when it is not translated (name, code…)
     *
     * @return array{id: int|string, label: string, labelLocale?: string|null}
     */
    public function row(object|array $item): array;
}
