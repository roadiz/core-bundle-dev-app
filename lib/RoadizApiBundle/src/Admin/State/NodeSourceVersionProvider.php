<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSourceVersion;
use RZ\Roadiz\ApiBundle\Repository\AdminLogEntryRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/nodes/{id}/sources/{locale}/versions` (versions of a node-source, newest first)
 * and `GET …/versions/{version}` (with its field values). 403 without ROLE_ACCESS_VERSIONS, as the
 * back-office versions menu, then 404 unless NodeVoter::READ is granted on the node, the node has
 * a source in that locale and, for the item, the version exists.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminNodeSourceVersion>
 */
final readonly class NodeSourceVersionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
        private AdminLogEntryRepository $logEntryRepository,
        private AdminNodeNormalizer $normalizer,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNodeSourceVersion>|AdminNodeSourceVersion|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminNodeSourceVersion|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        // Before any lookup: the role is subject-less, a refusal reveals nothing.
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_VERSIONS')) {
            throw new AccessDeniedHttpException('Access denied to versions.');
        }

        $source = $this->getSource($uriVariables['id'] ?? null, $uriVariables['locale'] ?? null);
        if ($operation instanceof CollectionOperationInterface) {
            return $this->pagination->paginateQuery(
                $this->logEntryRepository->createVersionsQueryBuilder($source ?? throw new NotFoundHttpException('Not Found')),
                fn (UserLogEntry $entry) => self::toResource($source, $entry, null, null),
                $operation,
                $context,
            );
        }

        $version = $uriVariables['version'] ?? null;
        $state = null !== $source && (\is_int($version) || (\is_string($version) && ctype_digit($version)))
            ? $this->logEntryRepository->findVersionState($source, (int) $version)
            : null;
        if (null === $state) {
            return null;
        }
        [$entry, $values] = $state;

        return self::toResource($source, $entry, $values, $this->normalizer->versionFields($source, $values));
    }

    /**
     * The node-source of a readable node in a locale.
     */
    private function getSource(mixed $id, mixed $locale): ?NodesSources
    {
        $node = \is_int($id) || (\is_string($id) && ctype_digit($id)) ? $this->nodeRepository->find((int) $id) : null;
        if (null === $node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            return null;
        }
        foreach ($node->getNodeSources() as $source) {
            if ($source->getTranslation()->getLocale() === $locale) {
                return $source;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $values versioned property values (item only)
     * @param array<string, mixed>|null $fields
     */
    private static function toResource(NodesSources $source, UserLogEntry $entry, ?array $values, ?array $fields): AdminNodeSourceVersion
    {
        $title = $values['title'] ?? null;
        $publishedAt = $values['publishedAt'] ?? null;

        return new AdminNodeSourceVersion(
            $source,
            (int) $source->getNode()->getId(),
            $source->getTranslation()->getLocale(),
            (int) $entry->getVersion(),
            (string) $entry->getAction(),
            $entry->getLoggedAt() ?? throw new \LogicException('A version has a date.'),
            $entry->getUsername(),
            \is_string($title) ? $title : null,
            $publishedAt instanceof \DateTime ? $publishedAt : null,
            $fields,
        );
    }
}
