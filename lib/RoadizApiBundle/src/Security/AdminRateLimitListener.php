<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Rate limit of the administration reads (safe methods), per user whatever the token or the IP:
 * `429 Too Many Requests` with `Retry-After` once the `roadiz_api_admin_read` limiter is
 * exhausted (prepended by RoadizApiExtension, 600 requests per minute by default, tunable in the
 * project's `framework.rate_limiter` configuration).
 *
 * No limiter (surface disabled): no limit.
 */
#[AsEventListener]
final readonly class AdminRateLimitListener
{
    public const string LIMITER = 'roadiz_api_admin_read';

    public function __construct(
        private ?RateLimiterFactoryInterface $readLimiter = null,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        if (null === $this->readLimiter || AdminAuthentication::FIREWALL !== $event->getFirewallName() || !$event->getRequest()->isMethodSafe()) {
            return;
        }

        $limit = $this->readLimiter->create('user_'.$event->getUser()->getUserIdentifier())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests, retry later.');
        }
    }
}
