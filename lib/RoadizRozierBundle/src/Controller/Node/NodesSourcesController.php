<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use RZ\Roadiz\Contracts\NodeType\NodeTypeClassLocatorInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Form\Error\FormErrorSerializer;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use RZ\Roadiz\CoreBundle\NodeSource\VersionReverter;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\RozierBundle\Form\NodeSource\NodeSourceType;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Error\RuntimeError;

#[AsController]
final class NodesSourcesController extends AbstractController
{
    public function __construct(
        private readonly FormErrorSerializer $formErrorSerializer,
        private readonly DecoratedNodeTypes $nodeTypesBag,
        private readonly TranslatorInterface $translator,
        private readonly FormFactoryInterface $formFactory,
        private readonly TranslationRepository $translationRepository,
        private readonly NodeTypeClassLocatorInterface $nodeTypeClassLocator,
    ) {
    }

    #[Route(
        path: '/rz-admin/nodes/source/edit/{nodeSourceId}',
        name: 'nodesForwardSourcePage',
        requirements: [
            'nodeSourceId' => '[0-9]+',
        ],
    )]
    public function redirectEditSourceAction(
        Request $request,
        #[MapEntity(expr: 'repository.find(nodeSourceId)')]
        NodesSources $nodesSources,
    ): Response {
        return $this->redirectToRoute(
            'nodesEditSourcePage',
            [
                'nodeId' => $nodesSources->getNode()->getId(),
                'translationId' => $nodesSources->getTranslation()->getId(),
            ]
        );
    }

    #[Route(
        path: '/rz-admin/nodes/edit/{nodeId}/source/{translationId}',
        name: 'nodesEditSourcePage',
        requirements: [
            'nodeId' => '[0-9]+',
            'translationId' => '[0-9]+',
        ],
    )]
    public function editSourceAction(
        Request $request,
        int $nodeId,
        int $translationId,
        AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
        NodesSourcesUpdater $nodesSourcesUpdater,
        VersionReverter $versionReverter,
        UserLogEntryRepository $userLogEntryRepository,
        Actor $actor,
    ): Response {
        $source = $allStatusesNodesSourcesRepository->findOneBy(['node' => $nodeId, 'translation' => $translationId])
            ?? throw $this->createNotFoundException('Node source does not exist');
        $node = $source->getNode();
        $this->denyAccessUnlessGranted(NodeVoter::EDIT_CONTENT, $source->getNode());
        $canEditBaseContent = $this->isGranted(NodeVoter::EDIT_BASE_CONTENT, $node);

        $nodeType = $this->nodeTypesBag->get($node->getNodeTypeName());
        if (null === $nodeType) {
            throw new ResourceNotFoundException('Node type does not exist');
        }

        $assignation = [];
        $input = NodesSourcesInput::fromNodeSource($source, $nodeType);
        $readOnly = false;
        /*
         * Versioning: reverting would restore base fields too.
         */
        if ($canEditBaseContent && $this->isGranted('ROLE_ACCESS_VERSIONS')) {
            $assignation['versions'] = $userLogEntryRepository->getLogEntries($source);
            $versionNumber = $request->query->get('version');
            if (\is_numeric($versionNumber) && (int) $versionNumber > 0) {
                $versionNumber = (int) $versionNumber;
                // Previewed from the versioned values: the node-source itself is left untouched.
                $versionInput = $versionReverter->versionInput($actor, $source, $versionNumber)
                    ?? throw $this->createNotFoundException('Version does not exist');
                $input->values = [...$input->values, ...$versionInput->values];
                $readOnly = true;
                $assignation['currentVersionNumber'] = $versionNumber;
                foreach ($assignation['versions'] as $log) {
                    if ($log->getVersion() === $versionNumber) {
                        $assignation['currentVersion'] = $log;
                    }
                }
                $revertForm = $this->formFactory->createNamedBuilder('revertVersion')
                    ->add('version', HiddenType::class, ['data' => $versionNumber])
                    ->getForm();
                $revertForm->handleRequest($request);
                if ($revertForm->isSubmitted() && $revertForm->isValid()) {
                    $check = $versionReverter->check($actor, $source, $versionNumber);
                    foreach ($check->violations as $violation) {
                        $revertForm->addError(new FormError((string) $violation->getMessage()));
                    }
                    if ($check->isValid()) {
                        $versionReverter->revert($actor, $source, $versionNumber);
                        $this->addFlash('confirm', $this->translator->trans('node_source.%node_source%.updated.%translation%', [
                            '%node_source%' => $node->getNodeName(),
                            '%translation%' => $source->getTranslation()->getName(),
                        ]));
                        foreach ($check->warnings as $warning) {
                            $this->addFlash('warning', $warning);
                        }

                        return $this->getPostUpdateRedirection($source);
                    }
                }
                $assignation['revertForm'] = $revertForm->createView();
            }
        }

        $form = $this->createForm(
            NodeSourceType::class,
            $input,
            [
                'class' => $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType),
                'nodeType' => $nodeType,
                'nodeSource' => $source,
                'withVirtual' => true,
                'withTitle' => true,
                'lockBase' => !$canEditBaseContent,
                'disabled' => $readOnly,
            ]
        );
        // The form has read the current values: only the fields it submits are saved, the fields it does not
        // show (not viewable, locked) are left out.
        $input->values = [];
        $form->handleRequest($request);
        $isJsonRequest =
            $request->isXmlHttpRequest()
            || \in_array('application/json', $request->getAcceptableContentTypes())
        ;

        if ($form->isSubmitted()) {
            if ($form->isValid() && !$readOnly) {
                $check = $nodesSourcesUpdater->check($actor, $source, $input);
                $this->addViolations($form, $nodeType, $check->violations);
                if ($check->isValid()) {
                    $nodesSourcesUpdater->update($actor, $source, $input);
                    $this->addFlash('confirm', $this->translator->trans('node_source.%node_source%.updated.%translation%', [
                        '%node_source%' => $node->getNodeName(),
                        '%translation%' => $source->getTranslation()->getName(),
                    ]));
                    foreach ($check->warnings as $warning) {
                        $this->addFlash('warning', $warning);
                    }

                    if (!$isJsonRequest) {
                        return $this->getPostUpdateRedirection($source);
                    }

                    return new JsonResponse([
                        'status' => 'success',
                        'errors' => [],
                    ], Response::HTTP_OK);
                }
            }

            if ($readOnly) {
                $form->addError(new FormError('nodeSource.form.is_read_only'));
            }

            /*
             * Handle errors when Ajax POST requests
             */
            if ($isJsonRequest) {
                $errors = $this->formErrorSerializer->getErrorsAsArray($form);

                return new JsonResponse([
                    'status' => 'fail',
                    'errors' => $errors,
                    'message' => $this->translator->trans('form_has_errors.check_you_fields'),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $availableTranslations = $this->translationRepository->findAvailableTranslationsForNode($node);

        return $this->render('@RoadizRozier/nodes/editSource.html.twig', [
            ...$assignation,
            'translation' => $source->getTranslation(),
            'node' => $node,
            'source' => $source,
            'form' => $form->createView(),
            'readOnly' => $readOnly,
            'available_translations' => $availableTranslations,
        ]);
    }

    /**
     * Reports violations of NodesSourcesUpdater on the node-source form fields: the base fields are in its
     * "base" child, node-type fields are named after their variable name.
     */
    private function addViolations(FormInterface $form, NodeType $nodeType, ConstraintViolationListInterface $violations): void
    {
        foreach ($violations as $violation) {
            $name = preg_split('#[.\[]#', $violation->getPropertyPath())[0] ?? '';
            $child = $nodeType->getFieldByName($name)?->getVarName() ?? $name;
            $target = match (true) {
                $form->has($child) => $form->get($child),
                $form->has('base') && $form->get('base')->has($child) => $form->get('base')->get($child),
                default => $form,
            };
            $target->addError(new FormError(
                (string) $violation->getMessage(),
                $violation->getMessageTemplate(),
                $violation->getParameters(),
                $violation->getPlural(),
                $violation,
            ));
        }
    }

    /**
     * Return a remove form for requested nodeSource.
     *
     * @throws RuntimeError
     */
    #[Route(
        path: '/rz-admin/nodes/source/delete/{nodeSourceId}',
        name: 'nodesDeleteSourcePage',
        requirements: [
            'nodeSourceId' => '[0-9]+',
        ],
    )]
    public function removeAction(
        Request $request,
        #[MapEntity(expr: 'repository.find(nodeSourceId)', message: 'Node source does not exist')]
        NodesSources $ns,
        NodesSourcesUpdater $nodesSourcesUpdater,
        Actor $actor,
    ): Response {
        $node = $ns->getNode();
        $check = $nodesSourcesUpdater->checkRemoval($actor, $ns);
        if (!$check->isValid()) {
            throw new BadRequestHttpException((string) $check->violations->get(0)->getMessage());
        }

        $builder = $this->createFormBuilder()
                        ->add('nodeId', HiddenType::class, [
                            'data' => $ns->getId(),
                            'constraints' => [
                                new NotNull(),
                                new NotBlank(),
                            ],
                        ]);

        $form = $builder->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $translationName = $ns->getTranslation()->getName();
            $nodesSourcesUpdater->remove($actor, $ns);

            $ns = $node->getNodeSources()->first() ?: null;
            if (null === $ns) {
                throw new ResourceNotFoundException('No more node-source available for this node.');
            }

            $this->addFlash('confirm', $this->translator->trans('node_source.%node_source%.deleted.%translation%', [
                '%node_source%' => $node->getNodeName(),
                '%translation%' => $translationName,
            ]));

            return $this->redirectToRoute(
                'nodesEditSourcePage',
                ['nodeId' => $node->getId(), 'translationId' => $ns->getTranslation()->getId()]
            );
        }

        return $this->render('@RoadizRozier/nodes/deleteSource.html.twig', [
            'nodeSource' => $ns,
            'form' => $form->createView(),
        ]);
    }

    private function getPostUpdateRedirection(NodesSources $entity): Response
    {
        /** @var Translation $translation */
        $translation = $entity->getTranslation();

        return $this->redirectToRoute(
            'nodesEditSourcePage',
            [
                'nodeId' => $entity->getNode()->getId(),
                'translationId' => $translation->getId(),
            ]
        );
    }
}
