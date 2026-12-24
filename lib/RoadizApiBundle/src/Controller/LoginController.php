<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Login page of the `main` firewall when RoadizRozierBundle, which has its own one, is not registered. The form is
 * handled by StandaloneLoginAuthenticator.
 *
 * @internal
 */
final class LoginController extends AbstractController
{
    use TokenPagesTrait;

    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // Any other session (front-office account, second factor pending) may log in with another account.
        if ($this->isGranted('ROLE_BACKEND_USER')) {
            return self::secured($this->redirectToRoute('roadiz_api_tokens'));
        }

        // The last user name is not given back to the page.
        $response = self::secured($this->render('@RoadizApi/login.html.twig', [
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]));
        // "no-referrer" sends "Origin: null", which Symfony's stateless CSRF protection refuses.
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    public function logout(): never
    {
        throw $this->createNotFoundException('Set "logout.path: roadiz_api_logout" on the main firewall.');
    }
}
