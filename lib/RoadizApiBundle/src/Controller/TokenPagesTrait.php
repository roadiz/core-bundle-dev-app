<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;

/**
 * Guards shared by the back-office pages about personal API tokens (AbstractController only).
 *
 * @internal
 */
trait TokenPagesTrait
{
    private function backOfficeUser(): User
    {
        if ($this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException('Personal API tokens are not available to an impersonated user.');
        }
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isGranted('ROLE_BACKEND_USER')) {
            throw $this->createAccessDeniedException('Personal API tokens are only available to back-office users.');
        }

        return $user;
    }

    private static function secured(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        // Keep this Cache-Control: the session listener would otherwise replace it.
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
