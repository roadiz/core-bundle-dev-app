<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\AdminUserRepository;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\ApiTokenVoter;
use RZ\Roadiz\ApiBundle\Token\ApiTokenRevoker;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Back-office pages (firewall `main`) listing and revoking personal API tokens, with the rights of the administration
 * API: own tokens as `/api/admin/me/tokens`, tokens of another user as `/api/admin/users/{id}/tokens` (superadmins
 * only). Tokens are created by CliPagesController, for oneself only, and never edited.
 *
 * Never available to an impersonated session. Responses are never cached nor framed.
 *
 * @internal
 */
final class ApiTokenPagesController extends AbstractController
{
    use TokenPagesTrait;

    private const string REVOKE_CSRF = 'roadiz_api_token_revoke';

    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly AdminUserRepository $userRepository,
        private readonly ApiTokenRevoker $revoker,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function list(): Response
    {
        return $this->listPage($this->backOfficeUser(), true);
    }

    public function revoke(Request $request, int $tokenId): Response
    {
        $token = $this->activeToken($tokenId, $this->backOfficeUser());
        $this->denyAccessUnlessGranted(ApiTokenVoter::REVOKE_OWN, $token);

        return $this->revokePage(
            $request,
            $token,
            $this->generateUrl('roadiz_api_tokens'),
            fn () => $this->revoker->revokeOwn($token),
        );
    }

    public function userList(int $userId): Response
    {
        $this->backOfficeUser();
        // Checked first, as the API does: no user id oracle.
        $this->denyAccessUnlessGranted('ROLE_SUPERADMIN');

        return $this->listPage($this->viewableUser($userId), false);
    }

    public function userRevoke(Request $request, int $userId, int $tokenId, Actor $actor): Response
    {
        $this->backOfficeUser();
        $token = $this->activeToken($tokenId, $this->viewableUser($userId));
        $this->denyAccessUnlessGranted(ApiTokenVoter::ADMINISTER, $token);

        return $this->revokePage(
            $request,
            $token,
            $this->generateUrl('roadiz_api_user_tokens', ['userId' => $userId]),
            fn () => $this->revoker->revokeOfUser($actor, $token),
        );
    }

    private function viewableUser(int $userId): User
    {
        $user = $this->userRepository->find($userId);
        if (!$user instanceof User || !$this->isGranted(UserVoter::VIEW, $user)) {
            throw $this->createNotFoundException('User not found.');
        }

        return $user;
    }

    private function activeToken(int $tokenId, User $user): ApiToken
    {
        return $this->apiTokenRepository->findOneActiveOwnedBy($tokenId, $user)
            ?? throw $this->createNotFoundException('Token not found.');
    }

    private function listPage(User $user, bool $own): Response
    {
        return self::secured($this->render('@RoadizApi/tokens/list.html.twig', [
            'user' => $user,
            'own' => $own,
            'tokens' => $this->apiTokenRepository->findActiveByUser($user),
        ]));
    }

    /**
     * @param \Closure(): void $revoke
     */
    private function revokePage(Request $request, ApiToken $token, string $listUrl, \Closure $revoke): Response
    {
        $error = null;
        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::REVOKE_CSRF, $request->request->getString('_token'))) {
                $revoke();
                // ApiTokenRevoker logs the revocation: the message is only shown.
                $this->addFlash('confirm', $this->translator->trans('api_token.%name%.revoked', ['%name%' => $token->getName()]));

                return self::secured($this->redirect($listUrl));
            }
            $error = 'api_token.cli.error.form_token';
        }

        return self::secured($this->render('@RoadizApi/tokens/revoke.html.twig', [
            'token' => $token,
            'list_url' => $listUrl,
            'error' => $error,
            'csrf_token_id' => self::REVOKE_CSRF,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST)));
    }
}
