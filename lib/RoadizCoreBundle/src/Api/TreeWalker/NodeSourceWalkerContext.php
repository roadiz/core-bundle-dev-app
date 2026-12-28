<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Api\TreeWalker;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\Contracts\NodeType\NodeTypeClassLocatorInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\EntityApi\NodeSourceApi;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeResolver;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\StatusAwareRepository;
use RZ\TreeWalker\WalkerContextInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Stopwatch\Stopwatch;

#[Exclude]
readonly class NodeSourceWalkerContext implements WalkerContextInterface
{
    public function __construct(
        private Stopwatch $stopwatch,
        private NodeTypes $nodeTypesBag,
        private NodeSourceApi $nodeSourceApi,
        private RequestStack $requestStack,
        private ManagerRegistry $managerRegistry,
        private CacheItemPoolInterface $cacheAdapter,
        private NodeTypeResolver $nodeTypeResolver,
        private PreviewResolverInterface $previewResolver,
        private NodeTypeClassLocatorInterface $nodeTypeClassLocator,
        private bool $realmFiltered = true,
    ) {
    }

    /**
     * Children are filtered by the realms of the current user (NodesSourcesRepository::filterByDeniedRealms()).
     */
    public function isRealmFiltered(): bool
    {
        return $this->realmFiltered;
    }

    /**
     * A copy walking children whatever the current user realms, for a caller applying realm rules of its own
     * that must not depend on who runs it (search indexing runs anonymously in workers). Never for delivery.
     */
    public function withoutRealmFilter(): self
    {
        return new self(
            $this->stopwatch,
            $this->nodeTypesBag,
            $this->nodeSourceApi,
            $this->requestStack,
            $this->managerRegistry,
            $this->cacheAdapter,
            $this->nodeTypeResolver,
            $this->previewResolver,
            $this->nodeTypeClassLocator,
            false,
        );
    }

    public function getStopwatch(): Stopwatch
    {
        return $this->stopwatch;
    }

    public function getNodeTypesBag(): NodeTypes
    {
        return $this->nodeTypesBag;
    }

    /**
     * @deprecated Use getRepository
     */
    public function getNodeSourceApi(): NodeSourceApi
    {
        return $this->nodeSourceApi;
    }

    public function getRequestStack(): RequestStack
    {
        return $this->requestStack;
    }

    /**
     * @deprecated Use getMainRequest
     */
    public function getMasterRequest(): ?Request
    {
        return $this->requestStack->getMainRequest();
    }

    public function getMainRequest(): ?Request
    {
        return $this->requestStack->getMainRequest();
    }

    /**
     * @deprecated Use getRepository to ensure correct repository state
     */
    public function getManagerRegistry(): ManagerRegistry
    {
        return $this->managerRegistry;
    }

    /**
     * @param class-string $className
     */
    public function getRepository(string $className): ObjectRepository
    {
        $repository = $this->managerRegistry->getRepository($className);

        /*
         * We need to reset repository status state, because StatusAwareRepository is not a stateless service.
         * When using worker PHP runtimes (such as FrankenPHP or Swoole), this can lead to unpublish nodes being returned.
         */
        if ($repository instanceof StatusAwareRepository) {
            $repository->resetStatuses();
        }

        return $repository;
    }

    public function getEntityManager(): ObjectManager
    {
        return $this->managerRegistry->getManager();
    }

    public function getCacheAdapter(): CacheItemPoolInterface
    {
        return $this->cacheAdapter;
    }

    public function getNodeTypeResolver(): NodeTypeResolver
    {
        return $this->nodeTypeResolver;
    }

    public function getPreviewResolver(): PreviewResolverInterface
    {
        return $this->previewResolver;
    }

    public function getNodeTypeClassLocator(): NodeTypeClassLocatorInterface
    {
        return $this->nodeTypeClassLocator;
    }
}
