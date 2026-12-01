<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ApiPlatform\State\Pagination\TraversablePaginator;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Level;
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
 * `is_granted('ROLE_ACCESS_LOGS')`), `object` being the entity.
 *
 * Lists the logs of the subject and of the entities every supporting AdminLogScopeInterface adds
 * (the node-sources of a node…), newest first. The IP address and the raw additional data (user
 * email…) are null without ROLE_ACCESS_LOGS.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminLog>
 */
final readonly class AdminLogProvider implements AdminFilteredCollectionProviderInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.logs';
    public const string DEFAULT_SECURITY = "is_granted('READ', object)";
    public const string DEFAULT_LOGS_SECURITY = "is_granted('ROLE_ACCESS_LOGS')";

    /**
     * @param iterable<AdminLogScopeInterface> $scopes
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ManagerRegistry $managerRegistry,
        private ResourceAccessCheckerInterface $resourceAccessChecker,
        private AdminLogRepository $logRepository,
        private AdminPagination $pagination,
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
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $config = $operation->getExtraProperties()[self::EXTRA_PROPERTY] ?? null;
        $class = \is_array($config) ? ($config['class'] ?? null) : null;
        $security = \is_array($config) ? ($config['security'] ?? self::DEFAULT_SECURITY) : null;
        $logsSecurity = \is_array($config) ? ($config['logs_security'] ?? self::DEFAULT_LOGS_SECURITY) : null;
        if (!\is_string($class) || !class_exists($class) || !\is_string($security) || !\is_string($logsSecurity)) {
            throw new \LogicException(\sprintf('The logs operation "%s" must declare its subject: extraProperties.%s.class.', $operation->getName(), self::EXTRA_PROPERTY));
        }

        // ponytail: integer ids only; accept other identifiers when a subject needs them.
        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $subject = null !== $id ? $this->managerRegistry->getRepository($class)->find($id) : null;
        if (null === $subject || !$this->resourceAccessChecker->isGranted($class, $security, ['object' => $subject])) {
            throw new NotFoundHttpException('Not Found');
        }
        if (!$this->resourceAccessChecker->isGranted($class, $logsSecurity, ['object' => $subject])) {
            throw new AccessDeniedHttpException('Access denied to the logs of this entity.');
        }

        $full = $this->authorizationChecker->isGranted('ROLE_ACCESS_LOGS');

        return $this->pagination->paginateQuery(
            $this->logRepository->createEntityLogsQueryBuilder($this->entities($subject, $id)),
            fn (Log $log) => new AdminLog(
                $log,
                (int) $log->getId(),
                $log->getDatetime(),
                $log->getLevel(),
                Level::tryFrom($log->getLevel())?->getName(),
                $log->getMessage(),
                $log->getChannel(),
                $log->getUsername(),
                $log->getUserId(),
                null !== $log->getEntityClass() ? self::realClass($log->getEntityClass()) : null,
                null !== $log->getEntityId() ? (string) $log->getEntityId() : null,
                $full ? $log->getClientIp() : null,
                $full ? $log->getAdditionalData() : null,
            ),
            $operation,
            $context,
        );
    }

    /**
     * The subject and the entities of its supporting scopes.
     *
     * @return array<string, list<string>> ids by entity class
     */
    private function entities(object $subject, int $id): array
    {
        $entities = [self::realClass($subject::class) => [(string) $id]];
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
