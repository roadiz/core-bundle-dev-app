<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Document\DocumentUploader;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Form\Error\FormErrorSerializer;
use RZ\Roadiz\CoreBundle\Form\SettingType;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\ListManager\SessionListFilters;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\SettingVoter;
use RZ\Roadiz\CoreBundle\Setting\SettingInput;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings are created, changed and deleted by SettingManager, which votes and validates them: forms are bound to a
 * SettingInput, never to the stored setting. A new document value is uploaded with DocumentUploader, which requires
 * the documents role, in the same transaction; an empty document field keeps the current document. SettingManager
 * logs each change: the confirmation is only shown.
 */
#[AsController]
final class SettingController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly SettingManager $settingManager,
        private readonly DocumentUploader $documentUploader,
        private readonly TransactionRunner $transactionRunner,
        private readonly FormFactoryInterface $formFactory,
        private readonly FormErrorSerializer $formErrorSerializer,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly EntityListManagerFactoryInterface $entityListManagerFactory,
        private readonly Settings $settingsBag,
    ) {
    }

    /**
     * List every setting.
     */
    public function indexAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_SETTINGS');
        $assignation = [];

        if (null !== $response = $this->commonSettingList($request, null, $assignation)) {
            return $response;
        }

        return $this->render('@RoadizRozier/settings/list.html.twig', $assignation);
    }

    public function byGroupAction(Request $request, int $settingGroupId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_SETTINGS');

        /** @var SettingGroup|null $settingGroup */
        $settingGroup = $this->managerRegistry
            ->getRepository(SettingGroup::class)
            ->find($settingGroupId);

        if (null === $settingGroup) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(SettingVoter::READ, $settingGroup);

        $assignation['settingGroup'] = $settingGroup;

        if (null !== $response = $this->commonSettingList($request, $settingGroup, $assignation)) {
            return $response;
        }

        return $this->render('@RoadizRozier/settings/list.html.twig', $assignation);
    }

    protected function commonSettingList(Request $request, ?SettingGroup $settingGroup, array &$assignation): ?Response
    {
        $criteria = [];
        if (null !== $settingGroup) {
            $criteria = ['settingGroup' => $settingGroup];
        }
        /*
         * Manage get request to filter list
         */
        $listManager = $this->entityListManagerFactory->createAdminEntityListManager(
            Setting::class,
            $criteria,
            ['name' => 'ASC']
        );
        $sessionListFilter = new SessionListFilters('settings_item_per_page');
        $sessionListFilter->handleItemPerPage($request, $listManager);

        $listManager->handle();

        $assignation['filters'] = $listManager->getAssignation();
        $settings = $listManager->getEntities();
        $assignation['settings'] = [];
        $isJson =
            $request->isXmlHttpRequest()
            || 'json' === $request->getRequestFormat('html')
            || \in_array(
                'application/json',
                $request->getAcceptableContentTypes()
            );

        /** @var Setting $setting */
        foreach ($settings as $setting) {
            $return = $this->handleSingleSettingForm($request, $setting, $settingGroup, $isJson);
            if ($return instanceof Response) {
                return $return;
            }
            $assignation['settings'][] = $return;
        }

        return null;
    }

    private function handleSingleSettingForm(
        Request $request,
        Setting $setting,
        ?SettingGroup $settingGroup,
        bool $isJson,
    ): array|Response {
        $input = SettingInput::fromSetting($setting);
        $form = $this->formFactory->createNamed($setting->getName(), SettingType::class, $input, [
            'shortEdit' => true,
            'data_class' => SettingInput::class,
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            if ($form->isValid() && $this->save($form, $setting, $input)) {
                $msg = $this->translator->trans('setting.%name%.updated', ['%name%' => $setting->getName()]);
                $this->addFlash('confirm', $msg);

                if ($isJson) {
                    return new JsonResponse([
                        'status' => 'success',
                        'message' => $msg,
                    ], Response::HTTP_ACCEPTED);
                }

                if (null !== $settingGroup) {
                    return $this->redirectToRoute(
                        'settingGroupsSettingsPage',
                        ['settingGroupId' => $settingGroup->getId()]
                    );
                }

                return $this->redirectToRoute('settingsHomePage');
            }
            if ($isJson) {
                return new JsonResponse([
                    'status' => 'failed',
                    'errors' => $this->formErrorSerializer->getErrorsAsArray($form),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $document = null;
        if ($setting->isDocuments()) {
            $document = $this->settingsBag->getDocument($setting->getName());
        }

        return [
            'setting' => $setting,
            'form' => $form->createView(),
            'document' => $document,
        ];
    }

    /**
     * Return an edition form for requested setting.
     */
    public function editAction(Request $request, int $settingId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_SETTINGS');
        /** @var Setting|null $setting */
        $setting = $this->managerRegistry
            ->getRepository(Setting::class)
            ->find($settingId);

        if (null === $setting) {
            throw $this->createNotFoundException();
        }
        $input = SettingInput::fromSetting($setting);
        $this->settingManager->checkUpdate($this->getActor(), $setting, $input);

        $form = $this->createForm(SettingType::class, $input, [
            'shortEdit' => false,
            'data_class' => SettingInput::class,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->save($form, $setting, $input)) {
            $this->addFlash('confirm', $this->translator->trans('setting.%name%.updated', ['%name%' => $setting->getName()]));

            return $this->redirectToRoute(
                'settingsEditPage',
                ['settingId' => $setting->getId()]
            );
        }

        return $this->render('@RoadizRozier/settings/edit.html.twig', [
            'form' => $form->createView(),
            'setting' => $setting,
        ]);
    }

    /**
     * Return a creation form for requested setting.
     */
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_SETTINGS');
        $input = new SettingInput();
        $this->settingManager->checkCreate($this->getActor(), $input);

        $form = $this->createForm(SettingType::class, $input, [
            'shortEdit' => false,
            'data_class' => SettingInput::class,
        ]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->settingManager->checkCreate($this->getActor(), $input))
        ) {
            $setting = $this->settingManager->create($this->getActor(), $input);
            $this->addFlash('confirm', $this->translator->trans('setting.%name%.created', ['%name%' => $setting->getName()]));

            return $this->redirectToRoute('settingsHomePage');
        }

        return $this->render('@RoadizRozier/settings/add.html.twig', [
            'form' => $form->createView(),
            'setting' => new Setting(),
        ]);
    }

    /**
     * Return a deletion form for requested setting.
     */
    public function deleteAction(Request $request, int $settingId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_SETTINGS');

        /** @var Setting|null $setting */
        $setting = $this->managerRegistry
            ->getRepository(Setting::class)
            ->find($settingId);

        if (null === $setting) {
            throw new ResourceNotFoundException();
        }
        $this->settingManager->checkDelete($this->getActor(), $setting);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->settingManager->delete($this->getActor(), $setting);
            $this->addFlash('confirm', $this->translator->trans('setting.%name%.deleted', ['%name%' => $setting->getName()]));

            return $this->redirectToRoute('settingsHomePage');
        }

        return $this->render('@RoadizRozier/settings/delete.html.twig', [
            'setting' => $setting,
            'form' => $form->createView(),
        ]);
    }

    /**
     * Saves the submitted values, uploading a new document value first, in the same transaction.
     *
     * @return bool whether the setting was saved, else the form holds the violations
     */
    private function save(FormInterface $form, Setting $setting, SettingInput $input): bool
    {
        $actor = $this->getActor();
        if (!$this->addViolations($form, $this->settingManager->checkUpdate($actor, $setting, $input))) {
            return false;
        }
        $file = $form->get('value')->getData();
        if (!$file instanceof UploadedFile) {
            $this->settingManager->update($actor, $setting, $input);

            return true;
        }
        if (!$this->addViolations($form->get('value'), $this->documentUploader->check($actor, $file))) {
            return false;
        }
        $this->transactionRunner->run(function () use ($actor, $setting, $input, $file): void {
            $input->value = $this->documentUploader->upload($actor, $file)->getId();
            $input->valueGiven = true;
            $this->settingManager->update($actor, $setting, $input);
        });

        return true;
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
