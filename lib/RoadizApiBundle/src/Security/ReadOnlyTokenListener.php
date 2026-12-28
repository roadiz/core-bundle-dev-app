<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Single enforcement point of read-only personal tokens on the `api_admin` firewall: an unsafe
 * request is refused (403) unless its operation declares `roadiz_api.safe: true`, or declares
 * `roadiz_api.dry_run: true` and the request carries the `dryRun=1` query parameter.
 *
 * Reads the security token of the request only (stateless). A token without the read-only
 * attribute is treated as read-only.
 */
#[AsEventListener]
final readonly class ReadOnlyTokenListener
{
    public const string SAFE = 'roadiz_api.safe';
    public const string DRY_RUN = 'roadiz_api.dry_run';

    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        if (AdminAuthentication::FIREWALL !== $event->getFirewallName()) {
            return;
        }
        $request = $event->getRequest();
        // Only an explicit `false` makes a token writable.
        $readOnly = $event->getAuthenticatedToken()->getAttributes()[AdminAuthentication::READ_ONLY] ?? true;
        if ($request->isMethodSafe() || false === $readOnly) {
            return;
        }

        $extraProperties = $this->getOperationExtraProperties($request);
        if (true === ($extraProperties[self::SAFE] ?? null)) {
            return;
        }
        if (true === ($extraProperties[self::DRY_RUN] ?? null) && '1' === $request->query->get('dryRun')) {
            return;
        }

        throw new AccessDeniedHttpException('This API token is read-only.');
    }

    /**
     * @return array<string, mixed>
     */
    private function getOperationExtraProperties(Request $request): array
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        $operationName = $request->attributes->get('_api_operation_name');
        if (!\is_string($resourceClass) || !\is_string($operationName) || !class_exists($resourceClass)) {
            return [];
        }

        try {
            return $this->resourceMetadataCollectionFactory->create($resourceClass)->getOperation($operationName)->getExtraProperties() ?? [];
        } catch (\Exception) {
            // Unknown operation: no exemption.
            return [];
        }
    }
}
