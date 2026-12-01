<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\NotPublishedNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/nodes`: nodes inside the actor's chroot (chroot included, as NodeVoter::READ),
 * filtered in the query so that totals only count readable nodes. A `parent` outside the chroot
 * is a 404. Invalid filters are a 400.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminNode>
 */
final readonly class NodeCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    private const array BOOLEAN_FILTERS = ['visible', 'locked', 'shadow'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private NotPublishedNodesSourcesRepository $nodesSourcesRepository,
        private AdminNodeNormalizer $normalizer,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNode>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $user = $this->adminAuthentication->getUser();
        $chroot = $this->chrootResolver->getChroot($user);
        $scope = null !== $chroot ? $this->offspringResolver->getAllOffspringIds($chroot) : null;

        $query = $context['filters'] ?? [];
        $filters = [];
        foreach (['search', 'nodeName'] as $name) {
            if (null !== $value = self::string($query, $name)) {
                $filters[$name] = $value;
            }
        }
        if (null !== $nodeTypes = self::strings($query, 'nodeType')) {
            $filters['nodeTypes'] = $nodeTypes;
        }
        if (null !== $statuses = self::strings($query, 'status')) {
            $filters['statuses'] = array_map(
                fn (string $label) => NodeStatus::tryFrom(NodeStatus::allLabelsAndValues()[$label] ?? 0)
                    ?? throw new BadRequestHttpException(\sprintf('Unknown status "%s".', $label)),
                $statuses,
            );
        }
        if (null !== $tags = self::strings($query, 'tags')) {
            $filters['tags'] = array_map(self::id(...), $tags);
        }
        if (null !== $parent = self::string($query, 'parent')) {
            $parentNode = $this->nodeRepository->find(self::id($parent));
            if (null === $parentNode || !$this->authorizationChecker->isGranted(NodeVoter::READ, $parentNode)) {
                throw new NotFoundHttpException('Parent node not found.');
            }
            $filters['parent'] = (int) $parentNode->getId();
        }
        foreach (self::BOOLEAN_FILTERS as $name) {
            if (null !== $value = self::string($query, $name)) {
                $filters[$name] = match ($value) {
                    'true', '1' => true,
                    'false', '0' => false,
                    default => throw new BadRequestHttpException(\sprintf('"%s" must be a boolean.', $name)),
                };
            }
        }
        foreach (['createdAt' => 'created', 'updatedAt' => 'updated'] as $name => $prefix) {
            foreach (self::map($query, $name) as $bound => $value) {
                if (!\in_array($bound, ['after', 'before'], true) || !\is_string($value)) {
                    throw new BadRequestHttpException(\sprintf('"%s" accepts "after" and "before" dates.', $name));
                }
                try {
                    $filters[$prefix.ucfirst($bound)] = new \DateTimeImmutable($value);
                } catch (\Exception) {
                    throw new BadRequestHttpException(\sprintf('"%s[%s]" must be a date.', $name, $bound));
                }
            }
        }
        $order = [];
        foreach (self::map($query, 'order') as $field => $direction) {
            if (!\in_array($field, AdminNodeRepository::ORDER_FIELDS, true) || !\is_string($direction) || !\in_array(strtoupper($direction), ['ASC', 'DESC'], true)) {
                throw new BadRequestHttpException(\sprintf('Nodes can be ordered by %s, "asc" or "desc".', implode(', ', AdminNodeRepository::ORDER_FIELDS)));
            }
            $order[$field] = 'DESC' === strtoupper($direction) ? 'DESC' : 'ASC';
        }
        if (null !== $path = self::string($query, 'path')) {
            $nodeId = $this->resolvePath($path);
            if (null === $nodeId) {
                return $this->pagination->paginateArray([], $this->toResource(...), $operation, $context);
            }
            $filters['id'] = $nodeId;
        }

        return $this->pagination->paginateQuery(
            $this->nodeRepository->createAdminListQueryBuilder($scope, false, $filters, $order),
            $this->toResource(...),
            $operation,
            $context,
        );
    }

    // ponytail: node-sources are lazy-loaded per node (one query per member); fetch-join them if
    // collections get slow.
    private function toResource(Node $node): AdminNode
    {
        return $this->normalizer->toResource($node, false);
    }

    /**
     * Node of a path as in public URLs (`/{locale}/{nodeName or URL alias}`, `/` for the home),
     * whatever its publication status (archived and deleted nodes excepted).
     */
    private function resolvePath(string $path): ?int
    {
        $tokens = array_values(array_filter(explode('/', $path), fn (string $token) => '' !== $token));
        $translation = isset($tokens[0]) ? $this->translationRepository->findOneByLocaleOrOverrideLocale(mb_strtolower($tokens[0])) : null;
        if (null !== $translation) {
            array_shift($tokens);
        }
        $translation ??= $this->translationRepository->findDefault();
        if (null === $translation) {
            return null;
        }

        $source = [] === $tokens
            ? $this->nodesSourcesRepository->findOneHomeByTranslation($translation)
            : $this->nodesSourcesRepository->findOneByIdentifierAndTranslation(mb_strtolower($tokens[\count($tokens) - 1]), $translation);

        return $source?->getNode()->getId();
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function string(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;
        if (null !== $value && !\is_string($value)) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a string.', $name));
        }
        $value = null !== $value ? trim($value) : null;

        return '' !== $value ? $value : null;
    }

    /**
     * A filter given once (`status=draft`) or several times (`status[]=draft&status[]=pending`).
     *
     * @param array<string, mixed> $query
     *
     * @return non-empty-list<string>|null
     */
    private static function strings(array $query, string $name): ?array
    {
        $values = $query[$name] ?? null;
        if (\is_string($values)) {
            $values = [$values];
        }
        if (null !== $values && (!\is_array($values) || !array_is_list($values) || [] !== array_filter($values, fn (mixed $value) => !\is_string($value)))) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a string or a list of strings.', $name));
        }
        $values = array_values(array_filter(array_map(trim(...), $values ?? []), fn (string $value) => '' !== $value));

        return [] !== $values ? $values : null;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<array-key, mixed>
     */
    private static function map(array $query, string $name): array
    {
        $value = $query[$name] ?? [];
        if (!\is_array($value)) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a map, e.g. %s[key]=value.', $name, $name));
        }

        return $value;
    }

    private static function id(string $value): int
    {
        if (1 !== preg_match('/^[1-9]\d*$/', $value)) {
            throw new BadRequestHttpException(\sprintf('"%s" is not an id.', $value));
        }

        return (int) $value;
    }
}
