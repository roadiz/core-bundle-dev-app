<?php

declare(strict_types=1);

namespace Themes\Rozier\Controllers;

use JMS\Serializer\SerializationContext;
use JMS\Serializer\SerializerInterface;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Importer\GroupsImporter;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Themes\Rozier\RozierApp;
use Twig\Error\RuntimeError;

class GroupsUtilsController extends RozierApp
{
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly GroupsImporter $groupsImporter
    ) {
    }

    /**
     * Export all Group data and roles in a Json file (.json).
     *
     * @param Request $request
     *
     * @return Response
     */
    public function exportAllAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_GROUPS');

        $existingGroup = $this->em()
                              ->getRepository(Group::class)
                              ->findAll();

        return new JsonResponse(
            $this->serializer->serialize(
                $existingGroup,
                'json',
                SerializationContext::create()->setGroups(['group'])
            ),
            Response::HTTP_OK,
            [
                'Content-Disposition' => sprintf('attachment; filename="%s"', 'group-all-' . date("YmdHis") . '.json'),
            ],
            true
        );
    }

    /**
     * Export a Group in a Json file (.json).
     *
     * @param Request $request
     * @param int     $id
     *
     * @return Response
     */
    public function exportAction(Request $request, int $id): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_GROUPS');

        $existingGroup = $this->em()->find(Group::class, $id);

        if (null === $existingGroup) {
            throw $this->createNotFoundException();
        }

        return new JsonResponse(
            $this->serializer->serialize(
                [$existingGroup], // need to wrap in array
                'json',
                SerializationContext::create()->setGroups(['group'])
            ),
            Response::HTTP_OK,
            [
                'Content-Disposition' => sprintf('attachment; filename="%s"', 'group-' . $existingGroup->getName() . '-' . date("YmdHis") . '.json'),
            ],
            true
        );
    }

    /**
     * Import a Json file (.rzt) containing Group datas and roles.
     *
     * @param Request $request
     *
     * @return Response
     * @throws RuntimeError
     */
    public function importJsonFileAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_GROUPS');

        $form = $this->buildImportJsonFileForm();

        $form->handleRequest($request);

        if (
            $form->isSubmitted() &&
            $form->isValid() &&
            !empty($form['group_file'])
        ) {
            /** @var UploadedFile $file */
            $file = $form['group_file']->getData();

            if ($file->isValid()) {
                $serializedData = file_get_contents($file->getPathname());
                if (false === $serializedData) {
                    throw new RuntimeError('Cannot read uploaded file.');
                }

                $groups = \json_decode($serializedData, true);

                if (!\is_array($groups)) {
                    $form->addError(new FormError($this->getTranslator()->trans('file.format.not_valid')));
                } elseif ([] !== $deniedRoles = $this->getDeniedRoles($groups)) {
                    $form->addError(new FormError($this->getTranslator()->trans(
                        'group.import.roles_not_granted.%roles%',
                        ['%roles%' => implode(', ', $deniedRoles)]
                    )));
                } elseif (!$this->isImportShapeValid($groups)) {
                    $form->addError(new FormError($this->getTranslator()->trans('file.format.not_valid')));
                } else {
                    $this->groupsImporter->import($serializedData);
                    $this->em()->flush();

                    $msg = $this->getTranslator()->trans('group.imported.updated');
                    $this->publishConfirmMessage($request, $msg);

                    // redirect even if its null
                    return $this->redirectToRoute(
                        'groupsHomePage'
                    );
                }
            } else {
                $form->addError(new FormError($this->getTranslator()->trans('file.not_uploaded')));
            }
        }

        $this->assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/groups/import.html.twig', $this->assignation);
    }

    /**
     * Roles of the imported groups that the current user is not granted. A user can only
     * import roles they already hold; super-admins may import any role. Runs on the decoded
     * file, before the importer, which writes to the database while deserializing.
     *
     * @param array<mixed> $groups
     *
     * @return list<string>
     */
    private function getDeniedRoles(array $groups): array
    {
        if ($this->isGranted('ROLE_SUPERADMIN')) {
            return [];
        }

        $deniedRoles = [];
        foreach ($groups as $group) {
            if (!\is_array($group)) {
                continue;
            }
            $roles = \is_array($group['roles'] ?? null) ? $group['roles'] : [];
            foreach (\is_array($group['role_entities'] ?? null) ? $group['role_entities'] : [] as $role) {
                $roles[] = \is_array($role) ? ($role['name'] ?? null) : null;
            }
            foreach ($roles as $role) {
                // Same name normalization as RoleRepository::findOneByName, used by the importer.
                if (\is_string($role) && !$this->isGranted($role = Role::cleanName($role))) {
                    $deniedRoles[] = $role;
                }
            }
        }

        return array_values(array_unique($deniedRoles));
    }

    /**
     * The importer deserializes without serialization groups: only the keys of the group export
     * are accepted, so that no other key reaches nested entities (users and their groups), and
     * role entities must be given by normalized name only, as JMS writes the name as given.
     *
     * @param array<mixed> $groups
     */
    private function isImportShapeValid(array $groups): bool
    {
        foreach ($groups as $group) {
            if (
                !\is_array($group) ||
                !\is_string($group['name'] ?? null) ||
                [] !== array_diff(array_keys($group), ['name', 'roles', 'role_entities']) ||
                !\is_array($group['role_entities'] ?? [])
            ) {
                return false;
            }
            foreach ($group['role_entities'] ?? [] as $role) {
                if (
                    !\is_array($role) ||
                    ['name'] !== array_keys($role) ||
                    !\is_string($role['name']) ||
                    Role::cleanName($role['name']) !== $role['name']
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return FormInterface
     */
    private function buildImportJsonFileForm(): FormInterface
    {
        $builder = $this->createFormBuilder()
                        ->add('group_file', FileType::class, [
                            'label' => 'group.file',
                        ]);

        return $builder->getForm();
    }
}
