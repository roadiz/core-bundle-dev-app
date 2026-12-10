<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\CustomForm;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormTranslationInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormWebhookInput;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminWithBulkController;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\CustomFormTranslationType;
use RZ\Roadiz\RozierBundle\Form\CustomFormType;
use RZ\Roadiz\RozierBundle\Form\CustomFormWebhookType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Custom forms are created, edited, deleted and given a webhook by CustomFormManager, which votes and validates: forms
 * are bound to a CustomFormInput or a CustomFormWebhookInput, never to the stored custom form, and the event hooks of
 * AbstractAdminController are not called by these pages. Values in other translations than the default one are edited
 * on their own page, bound to a CustomFormTranslationInput.
 */
class CustomFormController extends AbstractAdminWithBulkController
{
    use FormViolationsTrait;

    #[\Override]
    public static function getSubscribedServices(): array
    {
        return [
            ...parent::getSubscribedServices(),
            CustomFormManager::class => CustomFormManager::class,
        ];
    }

    #[\Override]
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);

        $input = new CustomFormInput();
        $form = $this->createForm(CustomFormType::class, $input);
        $form->handleRequest($request);
        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->customFormManager()->checkCreate($this->getActor(), $input))
        ) {
            $customForm = $this->customFormManager()->create($this->getActor(), $input);
            $this->addConfirmFlash('%namespace%.%item%.was_created', $customForm);

            return $this->getPostSubmitResponse($customForm, true, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = new CustomForm();

        return $this->render($this->getTemplateFolder().'/add.html.twig', $this->assignation);
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $customForm = $this->findCustomForm($id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $customForm);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($customForm);

        $input = CustomFormInput::fromCustomForm($customForm);
        $form = $this->createForm(CustomFormType::class, $input, ['custom_form' => $customForm]);
        $form->handleRequest($request);
        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->customFormManager()->checkUpdate($this->getActor(), $customForm, $input))
        ) {
            $this->customFormManager()->update($this->getActor(), $customForm, $input);
            $this->addConfirmFlash('%namespace%.%item%.was_updated', $customForm);

            return $this->getPostSubmitResponse($customForm, false, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $customForm;
        $this->assignation['available_translations'] = $this->managerRegistry->getRepository(Translation::class)->findAll();

        return $this->render($this->getTemplateFolder().'/edit.html.twig', $this->assignation);
    }

    /**
     * The default translation values are the custom form own values: its page is the edition one.
     */
    public function editTranslationAction(Request $request, int|string $id, int|string $translationId): Response
    {
        $customForm = $this->findCustomForm($id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $customForm);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessGranted(CustomFormVoter::EDIT, $customForm);
        $translationRepository = $this->managerRegistry->getRepository(Translation::class);
        $translation = $translationRepository->find($translationId) ?? throw $this->createNotFoundException();
        if ($translation->isDefaultTranslation()) {
            return $this->redirect($this->urlGenerator->generate('customFormsEditPage', ['id' => $customForm->getId()]));
        }

        $input = CustomFormTranslationInput::fromTranslation($customForm->getTranslationFor($translation));
        $form = $this->createForm(CustomFormTranslationType::class, $input, ['custom_form' => $customForm]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $check = $this->customFormManager()->checkTranslation($this->getActor(), $customForm, $translation, $input);
            if ($this->addViolations($form, $check)) {
                $this->customFormManager()->updateTranslation($this->getActor(), $customForm, $translation, $input);
                $this->addConfirmFlash('%namespace%.%item%.was_updated', $customForm);
                foreach ($check->warnings as $warning) {
                    $this->addFlash('warning', $warning);
                }

                return $this->redirect($this->urlGenerator->generate('customFormsEditTranslationPage', [
                    'id' => $customForm->getId(),
                    'translationId' => $translation->getId(),
                ]));
            }
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $customForm;
        $this->assignation['translation'] = $translation;
        $this->assignation['available_translations'] = $translationRepository->findAll();

        return $this->render($this->getTemplateFolder().'/edit_translation.html.twig', $this->assignation);
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $customForm = $this->findCustomForm($id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $customForm);
        $this->additionalAssignation($request);
        $check = $this->customFormManager()->checkDelete($this->getActor(), $customForm);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->customFormManager()->delete($this->getActor(), $customForm);
            $this->addConfirmFlash('%namespace%.%item%.was_deleted', $customForm);

            return $this->getPostDeleteResponse($customForm);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $customForm;
        $this->assignation['warnings'] = $check->warnings;

        return $this->render($this->getTemplateFolder().'/delete.html.twig', $this->assignation);
    }

    /**
     * Bulk deletion deletes each custom form with CustomFormManager, inside the transaction of the bulk action.
     */
    #[\Override]
    protected function removeItem(PersistableInterface $item): void
    {
        if (!$item instanceof CustomForm) {
            throw new \InvalidArgumentException('Item should be instance of '.CustomForm::class);
        }
        $this->customFormManager()->delete($this->getActor(), $item);
    }

    /**
     * CustomFormManager logs each removal: bulk actions only show the message.
     */
    #[\Override]
    protected function publishBulkConfirmMessage(Request $request, string $message, PersistableInterface $item): void
    {
        $this->addFlash('confirm', $message);
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof CustomForm;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'custom-form';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        return new CustomForm();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/custom-forms';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_CUSTOMFORMS';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return CustomForm::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return CustomFormType::class;
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        return ['createdAt' => 'DESC'];
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'customFormsHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'customFormsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof CustomForm) {
            return $item->getName();
        }
        throw new \InvalidArgumentException('Item should be instance of '.$this->getEntityClass());
    }

    #[\Override]
    protected function getBulkDeleteRouteName(): ?string
    {
        return 'customFormsBulkDeletePage';
    }

    /**
     * Edition, deletion and bulk deletion share this check: deleting votes as CustomFormManager does (a custom form
     * that has answers also requires deleting them), before any item of a bulk action is deleted.
     */
    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        if (!$item instanceof CustomForm) {
            throw new \InvalidArgumentException('Item should be instance of '.CustomForm::class);
        }
        $route = $this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_route');
        if (\in_array($route, ['customFormsDeletePage', 'customFormsBulkDeletePage'], true)) {
            $this->customFormManager()->checkDelete($this->getActor(), $item);

            return;
        }
        $this->denyAccessUnlessGranted(CustomFormVoter::EDIT, $item);
    }

    /**
     * Configure webhook settings for a custom form.
     */
    #[Route(
        path: '/rz-admin/custom-forms/webhook/{customForm}',
        name: 'customFormsEditWebhookPage',
        requirements: ['customForm' => '\d+'],
        methods: ['GET', 'POST'],
    )]
    public function webhookAction(Request $request, CustomForm $customForm): Response
    {
        $this->denyAccessUnlessGranted(CustomFormVoter::EDIT_WEBHOOK, $customForm);

        $input = CustomFormWebhookInput::fromCustomForm($customForm);
        $form = $this->createForm(CustomFormWebhookType::class, $input, ['custom_form' => $customForm]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->customFormManager()->checkUpdateWebhook($this->getActor(), $customForm, $input))
        ) {
            $this->customFormManager()->updateWebhook($this->getActor(), $customForm, $input);
            $this->addConfirmFlash('%namespace%.%item%.was_updated', $customForm);

            return $this->redirect($this->urlGenerator->generate(
                'customFormsEditWebhookPage',
                ['customForm' => $customForm->getId()]
            ));
        }

        return $this->render(
            '@RoadizRozier/custom-forms/webhook.html.twig',
            [
                'form' => $form->createView(),
                'item' => $customForm,
            ],
        );
    }

    private function findCustomForm(int|string $id): CustomForm
    {
        $customForm = $this->getRepository()->find($id);
        if (!$customForm instanceof CustomForm) {
            throw $this->createNotFoundException();
        }

        return $customForm;
    }

    private function addConfirmFlash(string $message, CustomForm $customForm): void
    {
        // CustomFormManager logs the change: the message is only shown.
        $this->addFlash('confirm', $this->translator->trans($message, [
            '%item%' => $customForm->getName(),
            '%namespace%' => $this->translator->trans($this->getNamespace()),
        ]));
    }

    private function customFormManager(): CustomFormManager
    {
        return $this->container->get(CustomFormManager::class);
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
