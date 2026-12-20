<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\State\ProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An admin item as its Get operation provides it (provider, votes and filters of the provider included), e.g. the
 * answer of a write on a sub-resource that returns its parent item.
 */
final readonly class AdminItem
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        #[Autowire(service: 'api_platform.state_provider.locator')]
        private ProviderInterface $provider,
    ) {
    }

    /**
     * @param string               $class        resource class declaring the Get operation
     * @param string               $name         Get operation name
     * @param array<string, mixed> $uriVariables URI variables of the Get operation
     * @param array<string, mixed> $context      provider context
     *
     * @throws NotFoundHttpException when the provider returns no item
     */
    public function get(string $class, string $name, array $uriVariables, array $context): object
    {
        $operation = $this->resourceMetadataCollectionFactory->create($class)->getOperation($name);
        $item = $this->provider->provide($operation, $uriVariables, $context);

        return \is_object($item) ? $item : throw new NotFoundHttpException('Not Found');
    }
}
