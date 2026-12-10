<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use Monolog\Level;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminLogRepository;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Global history (ROLE_ACCESS_LOGS, as the back-office history), newest first. Entries about an
 * entity the actor may not read are left out and not counted, filtered in the query: nodes and
 * node-sources outside the chroot or on the chroot node itself (NodeVoter::READ_LOGS), those of a
 * deleted node for a chrooted actor (LogVoter), raw documents and custom form attachments without
 * ROLE_ACCESS_CUSTOMFORMS (as the documents listing). Served by `GET /api/admin/logs`.
 *
 * @experimental the contract may still change
 */
final readonly class LogListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminLogRepository $logRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Log::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'History';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Log entries about entities the user may read, or about none, newest first.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('day', 'string', 'Day of the entries, `YYYY-MM-DD` (server time zone).'),
            new AdminListingFilter('loggedAt', 'dateRange', 'Date of the entries (bounds included).'),
            new AdminListingFilter('user', 'ids', 'Author user ids.'),
            new AdminListingFilter('entityClass', 'strings', 'Class of the entity the entries are about, e.g. `RZ\Roadiz\CoreBundle\Entity\NodesSources`.'),
            new AdminListingFilter('level', 'enums', 'Monolog levels.', values: array_keys(self::levels())),
            new AdminListingFilter('channel', 'strings', 'Monolog channels.'),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_LOGS');
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return AdminListingQuery::count($this->createQueryBuilder($actor, $filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return AdminListingQuery::page($this->createQueryBuilder($actor, $filters), $offset, $limit);
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Log);

        return ['id' => (int) $item->getId(), 'label' => mb_strimwidth($item->getMessage(), 0, 120, '…')];
    }

    /**
     * @return array<string, int> Monolog level values by lowercase name
     */
    private static function levels(): array
    {
        return array_combine(
            array_map(fn (Level $level) => strtolower($level->getName()), Level::cases()),
            array_map(fn (Level $level) => $level->value, Level::cases()),
        );
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $chroot = $this->chrootResolver->getChroot($actor->token?->getUser());
        // NodeVoter::READ_LOGS: inside the chroot, not on it.
        $readableNodeIds = null !== $chroot
            ? array_values(array_diff(array_map(intval(...), $this->offspringResolver->getAllOffspringIds($chroot)), [(int) $chroot->getId()]))
            : null;

        $filters = [];
        if (null !== $day = AdminQueryFilters::string($query, 'day')) {
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
            if (false === $start || $start->format('Y-m-d') !== $day) {
                throw new BadRequestHttpException('"day" must be a date, e.g. 2026-12-31.');
            }
            $filters['after'] = $start;
            $filters['before'] = $start->modify('+1 day -1 second');
        }
        foreach (AdminQueryFilters::map($query, 'loggedAt') as $bound => $value) {
            if (!\in_array($bound, ['after', 'before'], true) || !\is_string($value)) {
                throw new BadRequestHttpException('"loggedAt" accepts "after" and "before" dates.');
            }
            try {
                $date = new \DateTimeImmutable($value);
            } catch (\Exception) {
                throw new BadRequestHttpException(\sprintf('"loggedAt[%s]" must be a date.', $bound));
            }
            // Combined with `day`, the narrowest bound wins.
            $filters[$bound] = isset($filters[$bound]) ? ('after' === $bound ? max($filters[$bound], $date) : min($filters[$bound], $date)) : $date;
        }
        if (null !== $users = AdminQueryFilters::strings($query, 'user')) {
            $filters['users'] = array_map(fn (string $id) => (string) AdminQueryFilters::id($id), $users);
        }
        if (null !== $classes = AdminQueryFilters::strings($query, 'entityClass')) {
            $filters['entityClasses'] = array_map(fn (string $class) => ltrim($class, '\\'), $classes);
        }
        if (null !== $levels = AdminQueryFilters::strings($query, 'level')) {
            $filters['levels'] = array_map(
                fn (string $name) => self::levels()[$name] ?? throw new BadRequestHttpException(\sprintf('Unknown level "%s".', $name)),
                $levels,
            );
        }
        if (null !== $channels = AdminQueryFilters::strings($query, 'channel')) {
            $filters['channels'] = $channels;
        }

        return $this->logRepository->createAdminListQueryBuilder(
            $readableNodeIds,
            // CustomFormAnswerVoter::READ of Core only needs this role, for every answer.
            $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_CUSTOMFORMS'),
            $filters,
        );
    }
}
