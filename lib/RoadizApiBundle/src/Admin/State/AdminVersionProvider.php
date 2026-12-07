<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminVersion;
use RZ\Roadiz\ApiBundle\Admin\Version\AdminVersionNormalizerInterface;
use RZ\Roadiz\ApiBundle\Repository\AdminLogEntryRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /api/admin/{resource}/{id}/versions` (versions of an entity, newest first) and
 * `GET …/versions/{version}` (with its `data`) of any Gedmo loggable entity. The operation
 * declares the extra property
 * `roadiz_api.versions: {class: <entity class>, security: <expression>, versions_security: <expression>}`:
 * the subject is loaded by its id, 404 unless `security` grants it (default
 * `is_granted('READ', object)`), then 403 unless `versions_security` does (default
 * `is_granted('ROLE_ACCESS_VERSIONS')`), `object` being the entity (see AdminSubject).
 *
 * The values of a version are replayed without touching the entity, and serialized by the
 * AdminVersionNormalizerInterface supporting the subject, if any.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminVersion>
 */
final readonly class AdminVersionProvider implements AdminFilteredCollectionProviderInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.versions';
    public const string DEFAULT_VERSIONS_SECURITY = "is_granted('ROLE_ACCESS_VERSIONS')";

    /**
     * @param iterable<AdminVersionNormalizerInterface> $normalizers
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminSubject $adminSubject,
        private AdminLogEntryRepository $logEntryRepository,
        private AdminPagination $pagination,
        private UserLogEntryRepository $userLogEntryRepository,
        #[AutowireIterator(AdminVersionNormalizerInterface::class)]
        private iterable $normalizers,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminVersion>|AdminVersion|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminVersion|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $subject = $this->adminSubject->find($operation, self::EXTRA_PROPERTY, $uriVariables['id'] ?? null)
            ?? throw new NotFoundHttpException('Not Found');
        if (!$this->adminSubject->isGranted($operation, self::EXTRA_PROPERTY, 'versions_security', self::DEFAULT_VERSIONS_SECURITY, $subject)) {
            throw new AccessDeniedHttpException('Access denied to the versions of this entity.');
        }
        $id = (string) $this->adminSubject->id($subject);

        if ($operation instanceof CollectionOperationInterface) {
            return $this->pagination->paginateQuery(
                $this->logEntryRepository->createVersionsQueryBuilder($subject, $id),
                fn (UserLogEntry $entry) => self::toResource($subject, $id, $entry, null),
                $operation,
                $context,
            );
        }

        $version = $uriVariables['version'] ?? null;
        $state = \is_int($version) || (\is_string($version) && ctype_digit($version))
            ? $this->userLogEntryRepository->findVersionState($subject, $id, (int) $version)
            : null;
        if (null === $state) {
            return null;
        }
        [$entry, $data] = $state;
        foreach ($this->normalizers as $normalizer) {
            if ($normalizer->supports($subject)) {
                $data = $normalizer->normalize($subject, $data);
                break;
            }
        }

        return self::toResource($subject, $id, $entry, $data);
    }

    /**
     * @param array<string, mixed>|null $data item only
     */
    private static function toResource(object $subject, string $id, UserLogEntry $entry, ?array $data): AdminVersion
    {
        return new AdminVersion(
            $subject,
            $id,
            (int) $entry->getVersion(),
            (string) $entry->getAction(),
            $entry->getLoggedAt() ?? throw new \LogicException('A version has a date.'),
            $entry->getUsername(),
            $data,
        );
    }
}
