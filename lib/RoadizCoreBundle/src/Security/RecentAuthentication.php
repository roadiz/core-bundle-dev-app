<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Time of the last interactive authentication of a session (password, SSO, login link), for the
 * pages that issue personal API tokens and for accounts without password changing their credentials
 * (UserManager), which have no password to type again.
 *
 * Written on every login of a stateful firewall, except remember-me. With two-factor
 * authentication, the first factor writes it and completing the second factor, which is another
 * login, overwrites it; in between, the two-factor token cannot reach the back-office.
 *
 * @internal
 */
#[AsEventListener]
final readonly class RecentAuthentication
{
    public const string SESSION_KEY = '_roadiz.authenticated_at';
    /** Maximum age, in seconds, of a login accepted instead of typing the password again. */
    public const int SUDO_MAX_AGE = 300;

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
     * Never on a stateless firewall, whatever the session sent with the request: its credentials (API token, JWT) are
     * not a login.
     *
     * @param int $maxAge in seconds
     */
    public function isRecent(Request $request, int $maxAge): bool
    {
        if (!$request->hasSession() || false !== $this->security->getFirewallConfig($request)?->isStateless()) {
            return false;
        }
        $authenticatedAt = $request->getSession()->get(self::SESSION_KEY);
        $now = time();

        return \is_int($authenticatedAt) && $authenticatedAt <= $now && $authenticatedAt > $now - $maxAge;
    }
}
