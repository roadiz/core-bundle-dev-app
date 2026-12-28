<?php

declare(strict_types=1);

namespace RZ\Roadiz\TwoFactorBundle\Controller;

use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Routing\LinkTarget;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Traits\FormViolationsTrait;
use RZ\Roadiz\TwoFactorBundle\Security\TwoFactorResetter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Confirmation page resetting the two-factor authentication of a user with TwoFactorResetter, which votes,
 * logs the reset and notifies the user.
 */
final class TwoFactorUserResetController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly TwoFactorResetter $twoFactorResetter,
        private readonly UserRepository $userRepository,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function resetAction(Request $request, int $userId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_USERS');
        $user = $this->userRepository->find($userId) ?? throw $this->createNotFoundException();
        $check = $this->twoFactorResetter->checkReset($actor, $user);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check)) {
            $this->twoFactorResetter->reset($actor, $user);
            // TwoFactorResetter logs the reset: the message is only shown.
            $this->addFlash('confirm', $this->translator->trans('user.%name%.two_factor.reset', [
                '%name%' => $user->getUsername(),
            ]));

            // The security page of the user belongs to RoadizRozierBundle.
            return $this->redirect(
                LinkTarget::resolve($this->urlGenerator, 'usersSecurityPage', ['userId' => $user->getId()], UrlGeneratorInterface::ABSOLUTE_PATH)
                ?? $this->generateUrl('2fa_admin_two_factor')
            );
        }

        return $this->render('@RoadizTwoFactor/admin/reset_two_factor.html.twig', [
            'user' => $user,
            'warnings' => $check->warnings,
            'form' => $form->createView(),
        ]);
    }
}
