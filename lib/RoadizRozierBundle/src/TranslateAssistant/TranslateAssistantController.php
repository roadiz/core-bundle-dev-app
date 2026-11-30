<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\TranslateAssistant;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[AsController]
final readonly class TranslateAssistantController
{
    public function __construct(
        private TranslateAssistantInterface $translateAssistant,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[Route(
        path: '/rz-admin/translate-assistant/translate',
        name: 'translateAssistantTranslate',
        methods: ['POST'],
    )]
    public function translateAction(
        Request $request,
        #[MapRequestPayload] TranslateAssistantInput $dto,
    ): JsonResponse {
        $this->denyUnlessAllowed($request);

        return new JsonResponse(
            $this->translateAssistant->translate($dto)
        );
    }

    #[Route(
        path: '/rz-admin/translate-assistant/rephrase',
        name: 'translateAssistantRephrase',
        methods: ['POST'],
    )]
    public function rephraseAction(
        Request $request,
        #[MapRequestPayload] TranslateAssistantInput $dto,
    ): JsonResponse {
        $this->denyUnlessAllowed($request);

        return new JsonResponse(
            $this->translateAssistant->rephrase($dto)
        );
    }

    /*
     * Translate assistant calls a paid provider: back-office users only, from back-office pages only.
     * Sec-Fetch-Site, when sent, must be "same-origin". Browsers omit it on non-secure origins (HTTP
     * outside localhost) and before Safari 16.4: the Origin header, always sent on a POST fetch,
     * must then be this host. A request with neither header is refused.
     */
    private function denyUnlessAllowed(Request $request): void
    {
        if (!$this->authorizationChecker->isGranted('ROLE_BACKEND_USER')) {
            throw new AccessDeniedException();
        }
        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        $sameOrigin = null !== $fetchSite
            ? 'same-origin' === $fetchSite
            : $request->getSchemeAndHttpHost() === $request->headers->get('Origin');
        if (!$sameOrigin) {
            throw new BadRequestHttpException('Translate assistant only accepts same-origin requests.');
        }
    }
}
