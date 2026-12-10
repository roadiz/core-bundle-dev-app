<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Rate limit of the administration surface, per user whatever the token or the IP:
 * `429 Too Many Requests` with `Retry-After` once the limiter is exhausted. Reads (safe methods)
 * use `roadiz_api_admin_read` (600 requests per minute by default), writes (any other method,
 * `dryRun=1` included: it runs the same checks) use `roadiz_api_admin_write` (60 requests per
 * minute by default). Both are prepended by RoadizApiExtension and tunable in the project's
 * `framework.rate_limiter` configuration.
 *
 * No limiter (surface disabled): no limit.
 */
#[AsEventListener]
final readonly class AdminRateLimitListener
{
    public const string LIMITER = 'roadiz_api_admin_read';
    public const string WRITE_LIMITER = 'roadiz_api_admin_write';

    public function __construct(
        private ?RateLimiterFactoryInterface $readLimiter = null,
        private ?RateLimiterFactoryInterface $writeLimiter = null,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        if (AdminAuthentication::FIREWALL !== $event->getFirewallName()) {
            return;
        }

        $limiter = $event->getRequest()->isMethodSafe() ? $this->readLimiter : $this->writeLimiter;
        if (null === $limiter) {
            return;
        }

        $limit = $limiter->create('user_'.$event->getUser()->getUserIdentifier())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests, retry later.');
        }
    }
}
