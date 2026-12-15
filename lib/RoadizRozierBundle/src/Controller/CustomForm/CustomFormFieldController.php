<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\CustomForm;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldTranslationInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\CustomFormFieldTranslationType;
use RZ\Roadiz\RozierBundle\Form\CustomFormFieldType;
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
use Twig\Error\RuntimeError;

#[AsController]
/**
 * Custom form fields are created, edited and deleted by CustomFormManager, which votes and validates: forms are bound
 * to a CustomFormFieldInput, never to the stored field. Values in other translations than the default one are edited on
 * their own page, bound to a CustomFormFieldTranslationInput.
 */
final class CustomFormFieldController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly CustomFormManager $customFormManager,
    ) {
    }

    public function listAction(int $customFormId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');

        $customForm = $this->managerRegistry->getRepository(CustomForm::class)->find($customFormId);

        if (null === $customForm) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(CustomFormVoter::READ, $customForm);

        return $this->render('@RoadizRozier/custom-form-fields/list.html.twig', [
            'customForm' => $customForm,
            'fields' => $customForm->getFields(),
        ]);
    }

    public function editAction(Request $request, int $customFormFieldId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');
        $field = $this->findField($customFormFieldId);
        $this->denyAccessUnlessGranted(CustomFormVoter::EDIT, $field);

        $input = CustomFormFieldInput::fromField($field);
        $form = $this->createForm(CustomFormFieldType::class, $input, ['customForm' => $field->getCustomForm(), 'fieldName' => $field->getName()]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->customFormManager->checkUpdateField($actor, $field, $input))
        ) {
            $this->customFormManager->updateField($actor, $field, $input);
            // CustomFormManager logs the change: the message is only shown.
            $this->addFlash('confirm', $this->translator->trans('customFormField.%name%.updated', ['%name%' => $field->getName()]));

            return $this->redirectToRoute('customFormFieldsListPage', ['customFormId' => $field->getCustomForm()->getId()]);
        }

        return $this->render('@RoadizRozier/custom-form-fields/edit.html.twig', [
            'field' => $field,
            'form' => $form->createView(),
            'customForm' => $field->getCustomForm(),
            'available_translations' => $this->managerRegistry->getRepository(Translation::class)->findAll(),
        ]);
    }

    /**
     * The default translation values are the field own values: its page is the edition one.
     */
    public function editTranslationAction(Request $request, int $customFormFieldId, int $translationId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');
        $field = $this->findField($customFormFieldId);
        $this->denyAccessUnlessGranted(CustomFormVoter::EDIT, $field);
        $translationRepository = $this->managerRegistry->getRepository(Translation::class);
        $translation = $translationRepository->find($translationId) ?? throw new ResourceNotFoundException();
        if ($translation->isDefaultTranslation()) {
            return $this->redirectToRoute('customFormFieldsEditPage', ['customFormFieldId' => $field->getId()]);
        }

        $input = CustomFormFieldTranslationInput::fromTranslation($field->getTranslationFor($translation));
        $form = $this->createForm(CustomFormFieldTranslationType::class, $input, ['field' => $field]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $check = $this->customFormManager->checkFieldTranslation($actor, $field, $translation, $input);
            if ($this->addViolations($form, $check)) {
                $this->customFormManager->updateFieldTranslation($actor, $field, $translation, $input);
                $this->addFlash('confirm', $this->translator->trans('customFormField.%name%.updated', ['%name%' => $field->getName()]));
                foreach ($check->warnings as $warning) {
                    $this->addFlash('warning', $warning);
                }

                return $this->redirectToRoute('customFormFieldsEditTranslationPage', [
                    'customFormFieldId' => $field->getId(),
                    'translationId' => $translation->getId(),
                ]);
            }
        }

        return $this->render('@RoadizRozier/custom-form-fields/edit.html.twig', [
            'field' => $field,
            'form' => $form->createView(),
            'customForm' => $field->getCustomForm(),
            'translation' => $translation,
            'available_translations' => $translationRepository->findAll(),
        ]);
    }

    public function addAction(Request $request, int $customFormId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');

        $customForm = $this->managerRegistry
            ->getRepository(CustomForm::class)
            ->find($customFormId);

        if (null === $customForm) {
            throw new ResourceNotFoundException();
        }
        // Adding a field changes the custom form structure.
        $this->denyAccessUnlessGranted(CustomFormVoter::EDIT, $customForm);

        $input = new CustomFormFieldInput();
        $form = $this->createForm(CustomFormFieldType::class, $input, ['customForm' => $customForm]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->customFormManager->checkCreateField($actor, $customForm, $input))
        ) {
            $field = $this->customFormManager->createField($actor, $customForm, $input);
            $this->addFlash('confirm', $this->translator->trans('customFormField.%name%.created', ['%name%' => $field->getName()]));

            return $this->redirectToRoute('customFormFieldsListPage', ['customFormId' => $customFormId]);
        }

        return $this->render('@RoadizRozier/custom-form-fields/add.html.twig', [
            'customForm' => $customForm,
            'form' => $form->createView(),
            'field' => new CustomFormField(),
        ]);
    }

    /**
     * Return a deletion form for requested node.
     *
     * @throws RuntimeError
     */
    public function deleteAction(Request $request, int $customFormFieldId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS_DELETE');
        $field = $this->findField($customFormFieldId);
        $check = $this->customFormManager->checkDeleteField($actor, $field);

        $form = $this->buildDeleteForm($field);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $form->getData()['customFormFieldId'] == $field->getId()
        ) {
            $customFormId = $field->getCustomForm()->getId();
            $this->customFormManager->deleteField($actor, $field);
            $this->addFlash('confirm', $this->translator->trans('customFormField.%name%.deleted', ['%name%' => $field->getName()]));

            return $this->redirectToRoute('customFormFieldsListPage', ['customFormId' => $customFormId]);
        }

        return $this->render('@RoadizRozier/custom-form-fields/delete.html.twig', [
            'field' => $field,
            'form' => $form->createView(),
            'warnings' => $check->warnings,
        ]);
    }

    private function findField(int $customFormFieldId): CustomFormField
    {
        return $this->managerRegistry->getRepository(CustomFormField::class)->find($customFormFieldId)
            ?? throw new ResourceNotFoundException();
    }

    private function buildDeleteForm(CustomFormField $field): FormInterface
    {
        $builder = $this->createFormBuilder()
                        ->add('customFormFieldId', HiddenType::class, [
                            'data' => $field->getId(),
                            'constraints' => [
                                new NotNull(),
                                new NotBlank(),
                            ],
                        ]);

        return $builder->getForm();
    }
}
