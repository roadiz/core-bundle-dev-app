<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Exception\ResourceClassNotFoundException;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Rate limit of the administration surface, per user whatever the token or the IP:
 * `429 Too Many Requests` with `Retry-After` once the limiter is exhausted. Reads (safe methods)
 * use `roadiz_api_admin_read` (600 requests per minute by default), writes (any other method,
 * `dryRun=1` included: it runs the same checks) use `roadiz_api_admin_write` (60 requests per
 * minute by default). Costly reads, whose operation declares the `roadiz_api.costly: true` extra
 * property (usage, usage counts, reports, exports, downloads, whatever the method), use `roadiz_api_admin_costly` instead (30
 * requests per minute by default). All are prepended by RoadizApiExtension and tunable in the
 * project's `framework.rate_limiter` configuration.
 *
 * No limiter (surface disabled): no limit.
 *
 * @internal
 */
#[AsEventListener]
final readonly class AdminRateLimitListener
{
    public const string LIMITER = 'roadiz_api_admin_read';
    public const string WRITE_LIMITER = 'roadiz_api_admin_write';
    public const string COSTLY_LIMITER = 'roadiz_api_admin_costly';
    /** Operation extra property: a read consuming the costly budget. */
    public const string COSTLY = 'roadiz_api.costly';

    public function __construct(
        private ?RateLimiterFactoryInterface $readLimiter = null,
        private ?RateLimiterFactoryInterface $writeLimiter = null,
        private ?RateLimiterFactoryInterface $costlyLimiter = null,
        private ?ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory = null,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        if (AdminAuthentication::FIREWALL !== $event->getFirewallName()) {
            return;
        }

        $request = $event->getRequest();
        $limiter = match (true) {
            // Before writes: a costly read may be a POST (the documents zip archive).
            null !== $this->costlyLimiter && $this->isCostly($request) => $this->costlyLimiter,
            !$request->isMethodSafe() => $this->writeLimiter,
            default => $this->readLimiter,
        };
        if (null === $limiter) {
            return;
        }

        $limit = $limiter->create('user_'.$event->getUser()->getUserIdentifier())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests, retry later.');
        }
    }

    /**
     * The firewall authenticates after routing: the API Platform operation is known from the route.
     */
    private function isCostly(Request $request): bool
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        $operationName = $request->attributes->get('_api_operation_name');
        if (null === $this->resourceMetadataCollectionFactory || !\is_string($resourceClass) || !\is_string($operationName)) {
            return false;
        }
        try {
            $operation = $this->resourceMetadataCollectionFactory->create($resourceClass)->getOperation($operationName);
        } catch (OperationNotFoundException|ResourceClassNotFoundException) {
            return false;
        }

        return true === ($operation->getExtraProperties()[self::COSTLY] ?? null);
    }
}
