<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Time of the last interactive authentication of a session (password, SSO, login link), for the
 * pages that issue personal API tokens.
 *
 * Written on every login of a stateful firewall, except remember-me. With two-factor
 * authentication, the first factor writes it and completing the second factor, which is another
 * login, overwrites it; in between, the two-factor token cannot reach the back-office.
 */
#[AsEventListener]
final readonly class RecentAuthentication
{
    public const string SESSION_KEY = '_roadiz_api.authenticated_at';

    public function __construct(
        private Security $security,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if (
            $event->getAuthenticator() instanceof RememberMeAuthenticator
            || !$request->hasSession()
            || false !== $this->security->getFirewallConfig($request)?->isStateless()
        ) {
            return;
        }

        $request->getSession()->set(self::SESSION_KEY, time());
    }

    /**
     * @param int $maxAge in seconds
     */
    public function isRecent(Request $request, int $maxAge): bool
    {
        if (!$request->hasSession()) {
            return false;
        }
        $authenticatedAt = $request->getSession()->get(self::SESSION_KEY);
        $now = time();

        return \is_int($authenticatedAt) && $authenticatedAt <= $now && $authenticatedAt > $now - $maxAge;
    }
}
