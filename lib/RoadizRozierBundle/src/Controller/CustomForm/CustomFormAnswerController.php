<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\CustomForm;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class CustomFormAnswerController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly EntityListManagerFactoryInterface $entityListManagerFactory,
        private readonly TranslatorInterface $translator,
        private readonly CustomFormManager $customFormManager,
    ) {
    }

    public function listAction(Request $request, int $customFormId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');

        $customForm = $this->managerRegistry
            ->getRepository(CustomForm::class)
            ->find($customFormId)
            ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted(CustomFormVoter::READ, $customForm);

        $listManager = $this->entityListManagerFactory->createAdminEntityListManager(
            CustomFormAnswer::class,
            ['customForm' => $customForm],
            ['submittedAt' => 'DESC']
        );
        $listManager->handle();
        $answers = $listManager->getEntities();
        foreach ($answers as $answer) {
            $this->denyAccessUnlessGranted(CustomFormAnswerVoter::READ, $answer);
        }

        return $this->render('@RoadizRozier/custom-form-answers/list.html.twig', [
            'customForm' => $customForm,
            'filters' => $listManager->getAssignation(),
            'custom_form_answers' => $answers,
        ]);
    }

    public function deleteAction(Request $request, int $customFormAnswerId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS_DELETE');

        $customFormAnswer = $this->managerRegistry
            ->getRepository(CustomFormAnswer::class)
            ->find($customFormAnswerId);

        if (!$customFormAnswer instanceof CustomFormAnswer) {
            throw new ResourceNotFoundException();
        }
        $this->customFormManager->checkDeleteAnswer($actor, $customFormAnswer);

        $form = $this->buildDeleteForm($customFormAnswer);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            $customFormId = $customFormAnswer->getCustomForm()->getId();
            $msg = $this->translator->trans('customFormAnswer.%id%.deleted', ['%id%' => $customFormAnswer->getId()]);
            $this->customFormManager->deleteAnswer($actor, $customFormAnswer);
            // CustomFormManager logs the deletion: the message is only shown.
            $this->addFlash('confirm', $msg);

            return $this->redirectToRoute('customFormAnswersHomePage', ['customFormId' => $customFormId]);
        }

        return $this->render('@RoadizRozier/custom-form-answers/delete.html.twig', [
            'customFormAnswer' => $customFormAnswer,
            'form' => $form->createView(),
        ]);
    }

    private function buildDeleteForm(CustomFormAnswer $customFormAnswer): FormInterface
    {
        $builder = $this->createFormBuilder()
                        ->add('customFormAnswerId', HiddenType::class, [
                            'data' => $customFormAnswer->getId(),
                            'constraints' => [
                                new NotNull(),
                                new NotBlank(),
                            ],
                        ]);

        return $builder->getForm();
    }
}
