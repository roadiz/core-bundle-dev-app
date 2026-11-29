<?php

declare(strict_types=1);

namespace Themes\Rozier\Controllers;

use Doctrine\Common\Cache\CacheProvider;
use JMS\Serializer\SerializationContext;
use JMS\Serializer\SerializerInterface;
use RZ\Roadiz\CoreBundle\Importer\RolesImporter;
use RZ\Roadiz\CoreBundle\Entity\Role;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Themes\Rozier\RozierApp;
use Twig\Error\RuntimeError;

class RolesUtilsController extends RozierApp
{
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly RolesImporter $rolesImporter
    ) {
    }

    /**
     * Export a Role in a Json file
     *
     * @param Request $request
     * @param int $id
     *
     * @return Response
     */
    public function exportAction(Request $request, int $id): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_ROLES');

        /** @var Role|null $existingRole */
        $existingRole = $this->em()->find(Role::class, $id);

        if (null === $existingRole) {
            throw $this->createNotFoundException();
        }

        return new JsonResponse(
            $this->serializer->serialize(
                [$existingRole],
                'json',
                SerializationContext::create()->setGroups(['role'])
            ),
            Response::HTTP_OK,
            [
                'Content-Disposition' => sprintf('attachment; filename="%s"', 'role-' . $existingRole->getName() . '-' . date("YmdHis") . '.json'),
            ],
            true
        );
    }

    /**
     * Import a Json file containing Roles.
     *
     * @param Request $request
     *
     * @return Response
     * @throws RuntimeError
     */
    public function importJsonFileAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_ROLES');

        $form = $this->buildImportJsonFileForm();
        $form->handleRequest($request);

        if (
            $form->isSubmitted() &&
            $form->isValid() &&
            !empty($form['role_file'])
        ) {
            $file = $form['role_file']->getData();

            if ($file->isValid()) {
                $serializedData = file_get_contents($file->getPathname());
                if (false === $serializedData) {
                    throw new RuntimeError('Cannot read uploaded file.');
                }

                $roles = \json_decode($serializedData, true);

                if (!\is_array($roles)) {
                    $form->addError(new FormError($this->getTranslator()->trans('file.format.not_valid')));
                } elseif ([] !== $deniedRoles = $this->getDeniedRoles($roles)) {
                    $form->addError(new FormError($this->getTranslator()->trans(
                        'group.import.roles_not_granted.%roles%',
                        ['%roles%' => implode(', ', $deniedRoles)]
                    )));
                } elseif ($this->isImportShapeValid($roles) && $this->rolesImporter->import($serializedData)) {
                    $msg = $this->getTranslator()->trans('role.imported');
                    $this->publishConfirmMessage($request, $msg);

                    $this->em()->flush();

                    // Clear result cache
                    $cacheDriver = $this->em()->getConfiguration()->getResultCacheImpl();
                    if ($cacheDriver instanceof CacheProvider) {
                        $cacheDriver->deleteAll();
                    }

                    // redirect even if its null
                    return $this->redirectToRoute(
                        'rolesHomePage'
                    );
                } else {
                    $form->addError(new FormError($this->getTranslator()->trans('file.format.not_valid')));
                }
            } else {
                $form->addError(new FormError($this->getTranslator()->trans('file.not_uploaded')));
            }
        }

        $this->assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/roles/import.html.twig', $this->assignation);
    }

    /**
     * Roles the current user is not granted but that the imported file attaches to a group
     * (`groups` key). Creating a role without a group grants nothing; attaching one to a group
     * requires holding it, super-admins excepted. Runs on the decoded file, before the importer,
     * which writes to the database while deserializing.
     *
     * @param array<mixed> $roles
     *
     * @return list<string>
     */
    private function getDeniedRoles(array $roles): array
    {
        if ($this->isGranted('ROLE_SUPERADMIN')) {
            return [];
        }

        $deniedRoles = [];
        foreach ($roles as $role) {
            if (!\is_array($role) || !\is_string($role['name'] ?? null) || empty($role['groups'])) {
                continue;
            }
            // Same name normalization as RoleRepository::findOneByName, used by the importer.
            if (!$this->isGranted($name = Role::cleanName($role['name']))) {
                $deniedRoles[] = $name;
            }
        }

        return array_values(array_unique($deniedRoles));
    }

    /**
     * The importer deserializes without serialization groups: only the keys of the role export
     * are accepted, groups are given by name only (no nested roles or users), and role names
     * must be normalized, as JMS writes the name as given over the existing role.
     *
     * @param array<mixed> $roles
     */
    private function isImportShapeValid(array $roles): bool
    {
        foreach ($roles as $role) {
            if (
                !\is_array($role) ||
                !\is_string($role['name'] ?? null) ||
                Role::cleanName($role['name']) !== $role['name'] ||
                [] !== array_diff(array_keys($role), ['name', 'groups', 'class_name']) ||
                !\is_array($role['groups'] ?? [])
            ) {
                return false;
            }
            foreach ($role['groups'] ?? [] as $group) {
                if (!\is_array($group) || ['name'] !== array_keys($group) || !\is_string($group['name'])) {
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
                        ->add('role_file', FileType::class, [
                            'label' => 'role.file',
                        ]);

        return $builder->getForm();
    }
}
