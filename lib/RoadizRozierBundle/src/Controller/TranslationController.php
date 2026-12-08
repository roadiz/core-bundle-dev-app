<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Translation\TranslationInput;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use RZ\Roadiz\RozierBundle\Form\TranslationType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translations are created, changed, made default and deleted by TranslationManager, which votes and validates them:
 * forms are bound to a TranslationInput, never to the stored translation. TranslationManager logs each change: the
 * confirmation is only shown.
 */
#[AsController]
final class TranslationController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly TranslationManager $translationManager,
        private readonly EntityListManagerFactoryInterface $entityManagerFactory,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly FormFactoryInterface $formFactory,
    ) {
    }

    public function indexAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TRANSLATIONS');

        $assignation = [];
        $assignation['translations'] = [];

        $listManager = $this->entityManagerFactory->createAdminEntityListManager(
            Translation::class
        );
        $listManager->handle();

        $assignation['filters'] = $listManager->getAssignation();
        $translations = $listManager->getEntities();

        /** @var Translation $translation */
        foreach ($translations as $translation) {
            // Make default forms
            $form = $this->formFactory
                ->createNamedBuilder('default_trans_'.$translation->getId(), FormType::class)
                ->getForm();
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                $check = $this->translationManager->checkMakeDefault($this->getActor(), $translation);
                if ($check->isValid()) {
                    $this->translationManager->makeDefault($this->getActor(), $translation);
                    $this->addFlash('confirm', $this->translator->trans('translation.%name%.made_default', ['%name%' => $translation->getName()]));
                }
                foreach ($check->violations as $violation) {
                    $this->addFlash('error', (string) $violation->getMessage());
                }

                /*
                 * Force redirect to avoid resending form when refreshing page
                 */
                return $this->redirectToRoute(
                    'translationsHomePage'
                );
            }

            $assignation['translations'][] = [
                'translation' => $translation,
                'defaultForm' => $form->createView(),
            ];
        }

        return $this->render('@RoadizRozier/translations/list.html.twig', $assignation);
    }

    public function editAction(Request $request, int $translationId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TRANSLATIONS');
        $translation = $this->findTranslation($translationId);
        $input = TranslationInput::fromTranslation($translation);
        $this->translationManager->checkUpdate($this->getActor(), $translation, $input);

        $form = $this->createForm(TranslationType::class, $input, ['data_class' => TranslationInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->translationManager->checkUpdate($this->getActor(), $translation, $input))
        ) {
            $this->translationManager->update($this->getActor(), $translation, $input);
            $this->addFlash('confirm', $this->translator->trans('translation.%name%.updated', ['%name%' => $translation->getName()]));

            /*
             * Force redirect to avoid resending form when refreshing page
             */
            return $this->redirectToRoute(
                'translationsEditPage',
                ['translationId' => $translation->getId()]
            );
        }

        return $this->render('@RoadizRozier/translations/edit.html.twig', [
            'translation' => $translation,
            'form' => $form->createView(),
        ]);
    }

    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TRANSLATIONS');
        $input = new TranslationInput();
        $this->translationManager->checkCreate($this->getActor(), $input);

        $form = $this->createForm(TranslationType::class, $input, ['data_class' => TranslationInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->translationManager->checkCreate($this->getActor(), $input))
        ) {
            $translation = $this->translationManager->create($this->getActor(), $input);
            $this->addFlash('confirm', $this->translator->trans('translation.%name%.created', ['%name%' => $translation->getName()]));

            /*
             * Force redirect to avoid resending form when refreshing page
             */
            return $this->redirectToRoute('translationsHomePage');
        }

        return $this->render('@RoadizRozier/translations/add.html.twig', [
            // The actions menu reads an empty translation, as before.
            'translation' => new Translation(),
            'form' => $form->createView(),
        ]);
    }

    public function deleteAction(Request $request, int $translationId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TRANSLATIONS');
        $translation = $this->findTranslation($translationId);
        $check = $this->translationManager->checkDelete($this->getActor(), $translation);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check)) {
            $name = $translation->getName();
            $this->translationManager->delete($this->getActor(), $translation);
            $this->addFlash('confirm', $this->translator->trans('translation.%name%.deleted', ['%name%' => $name]));

            return $this->redirectToRoute('translationsHomePage');
        }

        return $this->render('@RoadizRozier/translations/delete.html.twig', [
            'translation' => $translation,
            'warnings' => $check->warnings,
            'form' => $form->createView(),
        ]);
    }

    private function findTranslation(int $translationId): Translation
    {
        $translation = $this->managerRegistry
            ->getRepository(Translation::class)
            ->find($translationId);

        if (!$translation instanceof Translation) {
            throw new ResourceNotFoundException();
        }

        return $translation;
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
