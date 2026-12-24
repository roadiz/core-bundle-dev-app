<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Traits\FormViolationsTrait;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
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
use Twig\Error\RuntimeError;

#[AsController]
/**
 * Groups are imported and exported by UserGroupManager, which votes every imported role and the roles gained by
 * existing groups.
 */
final class GroupUtilsController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly UserGroupManager $userGroupManager,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Export all Group data and roles in a Json file (.json).
     */
    public function exportAllAction(Request $request, Actor $actor): Response
    {
        return $this->jsonFile($this->userGroupManager->export($actor), 'group-all-'.date('YmdHis').'.json');
    }

    /**
     * Export a Group in a Json file (.json).
     */
    public function exportAction(Request $request, int $id, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_GROUPS');
        $existingGroup = $this->managerRegistry->getRepository(Group::class)->find($id);
        if (null === $existingGroup) {
            throw $this->createNotFoundException();
        }

        return $this->jsonFile(
            $this->userGroupManager->export($actor, $existingGroup),
            'group-'.$existingGroup->getName().'-'.date('YmdHis').'.json',
        );
    }

    /**
     * Import a Json file containing Group datas and roles.
     *
     * @throws RuntimeError
     */
    public function importJsonFileAction(Request $request, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_GROUPS');

        $form = $this->buildImportJsonFileForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile|null $file */
            $file = $form->get('group_file')->getData();
            if (null === $file || !$file->isValid()) {
                $form->addError(new FormError($this->translator->trans('file.not_uploaded')));
            } else {
                $serializedData = (new Filesystem())->readFile($file->getPathname());
                if ($this->addViolations($form, $this->userGroupManager->checkImport($actor, $serializedData))) {
                    $this->userGroupManager->import($actor, $serializedData);
                    // UserGroupManager logs each group: the message is only shown.
                    $this->addFlash('confirm', $this->translator->trans('group.imported.updated'));

                    return $this->redirectToRoute('groupsHomePage');
                }
            }
        }

        return $this->render('@RoadizRozier/groups/import.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    private function jsonFile(string $json, string $filename): Response
    {
        return new JsonResponse($json, Response::HTTP_OK, [
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ], true);
    }

    private function buildImportJsonFileForm(): FormInterface
    {
        $builder = $this->createFormBuilder()
                        ->add('group_file', FileType::class, [
                            'label' => 'group.file',
                        ]);

        return $builder->getForm();
    }
}
