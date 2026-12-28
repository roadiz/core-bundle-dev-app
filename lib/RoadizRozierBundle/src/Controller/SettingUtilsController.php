<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings are exported and imported by SettingManager: an import is checked first, each invalid setting is shown on
 * the file field with its index in the file, and nothing is saved until every setting is valid.
 */
#[AsController]
final class SettingUtilsController extends AbstractController
{
    public function __construct(
        private readonly SettingManager $settingManager,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly LogTrail $logTrail,
    ) {
    }

    /**
     * Export all settings in a Json file.
     */
    public function exportAllAction(Request $request, ?int $settingGroupId = null): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_SETTINGS');
        $group = null;
        $fileName = 'settings-'.date('YmdHis').'.json';

        if (null !== $settingGroupId) {
            $group = $this->managerRegistry
                ->getRepository(SettingGroup::class)
                ->find($settingGroupId) ?? throw $this->createNotFoundException();
            $fileName = 'settings-'.\mb_strtolower(StringHandler::cleanForFilename($group->getName())).'-'.date('YmdHis').'.json';
        }

        return new JsonResponse(
            $this->settingManager->export($this->getActor(), $group),
            Response::HTTP_OK,
            [
                'Content-Disposition' => sprintf('attachment; filename="%s"', $fileName),
            ],
            true
        );
    }

    public function importJsonFileAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_SETTINGS');

        $form = $this->buildImportJsonFileForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $file = $form->get('setting_file')->getData();
            if ($file instanceof UploadedFile && $file->isValid()) {
                $json = (new Filesystem())->readFile($file->getPathname());
                $actor = $this->getActor();
                if ($this->addImportViolations($form, $this->settingManager->checkImport($actor, $json))) {
                    $this->settingManager->import($actor, $json);
                    $this->logTrail->publishConfirmMessage($request, $this->translator->trans('setting.imported'));

                    return $this->redirectToRoute('settingsHomePage');
                }
            } else {
                $form->addError(new FormError($this->translator->trans('file.not_uploaded')));
            }
        }

        return $this->render('@RoadizRozier/settings/import.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    /**
     * Adds the violations of the import check to the file field, prefixed with their path in the file.
     *
     * @return bool whether the check is valid
     */
    private function addImportViolations(FormInterface $form, CheckResult $check): bool
    {
        foreach ($check->violations as $violation) {
            $form->get('setting_file')->addError(new FormError(
                trim($violation->getPropertyPath().' '.$violation->getMessage()),
                $violation->getMessageTemplate(),
                $violation->getParameters(),
                $violation->getPlural(),
                $violation,
            ));
        }

        return $check->isValid();
    }

    private function buildImportJsonFileForm(): FormInterface
    {
        $builder = $this->createFormBuilder()
                        ->add('setting_file', FileType::class, [
                            'label' => 'settingFile',
                        ]);

        return $builder->getForm();
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
