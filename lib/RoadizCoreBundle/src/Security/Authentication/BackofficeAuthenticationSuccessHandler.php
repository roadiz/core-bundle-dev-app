<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authentication;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Routing\LinkTarget;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

final readonly class BackofficeAuthenticationSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private ManagerRegistry $managerRegistry,
        private string $backofficeHomeUrl = 'adminHomePage',
    ) {
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $user = $token->getUser();

        if ($user instanceof User) {
            $user->setLastLogin(new \DateTime('now'));
            $manager = $this->managerRegistry->getManagerForClass(User::class);
            $manager?->flush();
        }

        // Never built from the request parameters: no open redirect.
        return new RedirectResponse(
            LinkTarget::resolve($this->urlGenerator, $this->backofficeHomeUrl, referenceType: UrlGeneratorInterface::ABSOLUTE_PATH)
            ?? $request->getBasePath().'/'
        );
    }
}
