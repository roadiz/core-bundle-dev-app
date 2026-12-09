<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\User;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Event\UserSecurityActionsEvent;
use RZ\Roadiz\RozierBundle\Form\UserSecurityType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The account state and the chroot of a user are changed by UserManager, which votes and refuses to leave no active
 * superadmin: the form is bound to a UserSecurityInput, never to the stored user.
 */
#[AsController]
final class UserSecurityController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserManager $userManager,
        private readonly TransactionRunner $transactionRunner,
        private readonly TranslatorInterface $translator,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function securityAction(Request $request, int $userId, Actor $actor): Response
    {
        // Only user managers can review security
        $this->denyAccessUnlessGranted('ROLE_ACCESS_USERS');
        $user = $this->userRepository->find($userId) ?? throw new ResourceNotFoundException();
        $this->denyAccessUnlessGranted(UserVoter::EDIT_SECURITY, $user);
        $canChroot = $this->isGranted(UserVoter::EDIT_CHROOT, $user);

        $input = UserSecurityInput::fromUser($user);
        $form = $this->createForm(UserSecurityType::class, $input, ['canChroot' => $canChroot]);
        if ($canChroot) {
            $form->get('chroot')->setData($user->getChroot());
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $chroot = $canChroot ? $form->get('chroot')->getData() : null;
            $chroot = $chroot instanceof Node ? $chroot : null;
            $securityCheck = $this->userManager->checkUpdateSecurity($actor, $user, $input);
            $chrootCheck = $canChroot ? $this->userManager->checkUpdateChroot($actor, $user, $chroot) : new CheckResult();
            if ($this->addViolations($form, $securityCheck) && $this->addViolations($form, $chrootCheck)) {
                // Both changes in one transaction.
                $this->transactionRunner->run(function () use ($actor, $user, $input, $canChroot, $chroot): void {
                    $this->userManager->updateSecurity($actor, $user, $input);
                    if ($canChroot) {
                        $this->userManager->updateChroot($actor, $user, $chroot);
                    }
                });
                // UserManager logs the change: the message is only shown.
                $this->addFlash('confirm', $this->translator->trans(
                    'user.%name%.security.updated',
                    ['%name%' => $user->getUsername()]
                ));

                return $this->redirectToRoute(
                    'usersSecurityPage',
                    ['userId' => $user->getId()]
                );
            }
        }

        return $this->render('@RoadizRozier/users/security.html.twig', [
            'user' => $user,
            'form' => $form->createView(),
            'actions' => $this->eventDispatcher->dispatch(new UserSecurityActionsEvent($user))->getActions(),
        ]);
    }
}
