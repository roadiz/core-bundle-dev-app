<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\CoreBundle\Security\Authentication\RoadizAuthenticator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Password login of the `main` firewall in projects without RoadizRozierBundle. Everything but the URLs is shared with
 * RozierAuthenticator: CSRF token, last login, log of failures, and a target path only read from the session.
 */
final class StandaloneLoginAuthenticator extends RoadizAuthenticator
{
    #[\Override]
    public function supports(Request $request): bool
    {
        // The route does not exist while the administration surface is disabled: its URL cannot be generated.
        return 'roadiz_api_login' === $request->attributes->get('_route') && parent::supports($request);
    }

    #[\Override]
    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate('roadiz_api_login');
    }

    #[\Override]
    protected function getDefaultSuccessPath(Request $request): string
    {
        return $this->urlGenerator->generate('roadiz_api_tokens');
    }
}
