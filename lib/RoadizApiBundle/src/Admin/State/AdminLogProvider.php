<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Log\AdminLogScopeInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminLog;
use RZ\Roadiz\ApiBundle\Repository\AdminLogRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/{resource}/{id}/logs` of any entity. The operation declares the extra property
 * `roadiz_api.logs: {class: <entity class>, security: <expression>, logs_security: <expression>}`:
 * the subject is loaded by its id, 404 unless `security` grants it (default
 * `is_granted('READ', object)`), then 403 unless `logs_security` does (default
 * `is_granted('ROLE_ACCESS_LOGS')`), `object` being the entity (see AdminSubject).
 *
 * Lists the logs of the subject and of the entities every supporting AdminLogScopeInterface adds
 * (the node-sources of a node…), newest first. The IP address and the raw additional data (user
 * email…) are null without ROLE_ACCESS_LOGS.
 *
 * Also serves `GET /api/admin/logs`, the global history, from the LogListing its operation declares
 * (`roadiz_api.listing`), without the IP address, which the back-office never shows.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminLog>
 */
final readonly class AdminLogProvider implements AdminFilteredCollectionProviderInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.logs';
    public const string DEFAULT_LOGS_SECURITY = "is_granted('ROLE_ACCESS_LOGS')";

    /**
     * @param iterable<AdminLogScopeInterface> $scopes
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminSubject $adminSubject,
        private AdminLogRepository $logRepository,
        private AdminPagination $pagination,
        private AdminListingCollection $listingCollection,
        #[AutowireIterator(AdminLogScopeInterface::class)]
        private iterable $scopes,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminLog>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        if (isset($operation->getExtraProperties()[AdminListingRegistry::EXTRA_PROPERTY])) {
            return $this->listingCollection->provide($operation, $context, function (object|array $log): AdminLog {
                \assert($log instanceof Log);

                return AdminLog::fromEntity($log, false, true);
            });
        }

        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $subject = $this->adminSubject->find($operation, self::EXTRA_PROPERTY, $uriVariables['id'] ?? null)
            ?? throw new NotFoundHttpException('Not Found');
        if (!$this->adminSubject->isGranted($operation, self::EXTRA_PROPERTY, 'logs_security', self::DEFAULT_LOGS_SECURITY, $subject)) {
            throw new AccessDeniedHttpException('Access denied to the logs of this entity.');
        }

        $full = $this->authorizationChecker->isGranted('ROLE_ACCESS_LOGS');

        return $this->pagination->paginateQuery(
            $this->logRepository->createEntityLogsQueryBuilder($this->entities($subject)),
            fn (Log $log) => AdminLog::fromEntity($log, $full, $full),
            $operation,
            $context,
        );
    }

    /**
     * The subject and the entities of its supporting scopes.
     *
     * @return array<string, list<string>> ids by entity class
     */
    private function entities(object $subject): array
    {
        // A UUID is stored as its RFC 4122 string by Log::setEntityId(), as AdminSubject::id() returns it.
        $entities = [self::realClass($subject::class) => [(string) $this->adminSubject->id($subject)]];
        foreach ($this->scopes as $scope) {
            if (!$scope->supports($subject)) {
                continue;
            }
            foreach ($scope->getLogEntities($subject) as $class => $ids) {
                $entities[$class] = array_values(array_unique([...$entities[$class] ?? [], ...array_map(strval(...), $ids)]));
            }
        }

        return $entities;
    }

    private static function realClass(string $class): string
    {
        return str_starts_with($class, AdminLogRepository::PROXY_PREFIX) ? substr($class, \strlen(AdminLogRepository::PROXY_PREFIX)) : $class;
    }
}
