<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Form\UrlAliasType;
use RZ\Roadiz\CoreBundle\Node\NodeSeoManager;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionInput;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionManager;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\RedirectionRepository;
use RZ\Roadiz\CoreBundle\Repository\UrlAliasRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\RozierBundle\Form\NodeSource\NodeSourceSeoType;
use RZ\Roadiz\RozierBundle\Form\RedirectionType;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SeoController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly FormFactoryInterface $formFactory,
        private readonly TranslatorInterface $translator,
        private readonly AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
    ) {
    }

    #[Route(
        path: '/rz-admin/nodes/edit/{nodeId}/seo/{translationId}',
        name: 'nodesEditSEOPage',
        requirements: [
            'nodeId' => '[0-9]+',
            'translationId' => '[0-9]+',
        ],
        defaults: [
            'translationId' => null,
        ],
    )]
    public function editAliasesAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            evictCache: true,
            message: 'Node does not exist'
        )]
        Node $node,
        #[MapEntity(
            expr: 'translationId ? repository.find(translationId) : repository.findDefault()',
            message: 'Translation does not exist'
        )]
        Translation $translation,
        NodesSourcesUpdater $nodesSourcesUpdater,
        NodeSeoManager $nodeSeoManager,
        RedirectionManager $redirectionManager,
        RedirectionRepository $redirectionRepository,
        UrlAliasRepository $urlAliasRepository,
        Actor $actor,
    ): Response {
        /** @var NodesSources|false $source */
        $source = $node->getNodeSourcesByTranslation($translation)->first();

        if (false === $source) {
            throw new ResourceNotFoundException();
        }
        /*
         * URL aliases define node-source public URL, like title they are base content.
         */
        $this->denyAccessUnlessGranted(NodeVoter::EDIT_BASE_CONTENT, $source);

        $redirections = $redirectionRepository->findByNode($node);
        $uas = $urlAliasRepository->findAllFromNode($node->getId());
        $availableTranslations = $this->managerRegistry
            ->getRepository(Translation::class)
            ->findAvailableTranslationsForNode($node);

        $assignation = [];
        $assignation['node'] = $node;
        $assignation['source'] = $source;
        $assignation['aliases'] = [];
        $assignation['redirections'] = [];
        $assignation['translation'] = $translation;
        $assignation['available_translations'] = $availableTranslations;

        /*
         * SEO Form
         */
        // Only the SEO fields are sent: `required` is not checked on the other fields of the node-source.
        $seoInput = new NodesSourcesInput([
            'metaTitle' => $source->getMetaTitle(),
            'metaDescription' => $source->getMetaDescription(),
            'noIndex' => $source->isNoIndex(),
        ], requiredOnSentFieldsOnly: true);
        $seoForm = $this->createForm(NodeSourceSeoType::class, $seoInput);
        $seoForm->handleRequest($request);
        if ($seoForm->isSubmitted() && $seoForm->isValid()) {
            $check = $nodesSourcesUpdater->check($actor, $source, $seoInput);
            foreach ($check->violations as $violation) {
                $field = $violation->getPropertyPath();
                ($seoForm->has($field) ? $seoForm->get($field) : $seoForm)->addError(new FormError((string) $violation->getMessage()));
            }
            if ($check->isValid()) {
                $nodesSourcesUpdater->update($actor, $source, $seoInput);
                $this->addFlash('confirm', $this->translator->trans('node.seo.updated'));
                foreach ($check->warnings as $warning) {
                    $this->addFlash('warning', $warning);
                }

                return $this->redirectToRoute(
                    'nodesEditSEOPage',
                    ['nodeId' => $node->getId(), 'translationId' => $translation->getId()]
                );
            }
        }

        if (null !== $response = $this->handleAddRedirection($source, $request, $assignation, $redirectionManager, $actor)) {
            return $response;
        }
        /*
         * each url alias edit form
         */
        /** @var UrlAlias $alias */
        foreach ($uas as $alias) {
            if (null !== $response = $this->handleSingleUrlAlias($alias, $request, $assignation, $nodeSeoManager, $actor)) {
                return $response;
            }
        }

        /** @var Redirection $redirection */
        foreach ($redirections as $redirection) {
            if (null !== $response = $this->handleSingleRedirection($redirection, $request, $assignation, $redirectionManager, $actor)) {
                return $response;
            }
        }

        /*
         * Main ADD url alias form
         */
        $alias = new UrlAlias();
        $addAliasForm = $this->formFactory->createNamed(
            'add_urlalias_'.$node->getId(),
            UrlAliasType::class,
            $alias,
            [
                'with_translation' => true,
            ]
        );
        $addAliasForm->handleRequest($request);
        if ($addAliasForm->isSubmitted() && $addAliasForm->isValid()) {
            /** @var Translation $aliasTranslation */
            $aliasTranslation = $addAliasForm->get('translation')->getData();
            $aliasSource = $this->allStatusesNodesSourcesRepository->findOneByNodeAndTranslation($node, $aliasTranslation);
            if (null === $aliasSource) {
                $addAliasForm->addError(new FormError($this->translator->trans('url_alias.no_translation.%translation%', [
                    '%translation%' => $aliasTranslation->getName(),
                ])));
            } elseif ($this->addViolations($addAliasForm, $nodeSeoManager->checkAddAlias($actor, $aliasSource, $alias->getAlias()))) {
                $alias = $nodeSeoManager->addAlias($actor, $aliasSource, $alias->getAlias());
                $this->addFlash('confirm', $this->translator->trans('url_alias.%alias%.created.%translation%', [
                    '%alias%' => $alias->getAlias(),
                    '%translation%' => $aliasTranslation->getName(),
                ]));

                return $this->redirect($this->generateUrl(
                    'nodesEditSEOPage',
                    ['nodeId' => $node->getId(), 'translationId' => $translation->getId()]
                ).'#manage-aliases');
            }
        }

        $assignation['form'] = $addAliasForm->createView();
        if ($source->isReachable()) {
            $assignation['seoForm'] = $seoForm->createView();
        }

        return $this->render('@RoadizRozier/nodes/editAliases.html.twig', $assignation);
    }

    /**
     * Reports the violations of a check on the form.
     *
     * @return bool whether the check is valid
     */
    private function addViolations(FormInterface $form, CheckResult $check): bool
    {
        foreach ($check->violations as $violation) {
            $form->addError(new FormError((string) $violation->getMessage()));
        }

        return $check->isValid();
    }

    private function handleSingleUrlAlias(
        UrlAlias $alias,
        Request $request,
        array &$assignation,
        NodeSeoManager $nodeSeoManager,
        Actor $actor,
    ): ?RedirectResponse {
        // Bound to a detached copy, validated by NodeSeoManager: the stored alias is changed by the service only.
        $copy = (new UrlAlias())->setNodeSource($alias->getNodeSource())->setAlias($alias->getAlias());
        $editForm = $this->formFactory->createNamed(
            'edit_urlalias_'.$alias->getId(),
            UrlAliasType::class,
            $copy,
            ['validation_groups' => false]
        );
        $deleteForm = $this->formFactory->createNamed('delete_urlalias_'.$alias->getId());
        $redirection = fn (): RedirectResponse => $this->redirect($this->generateUrl(
            'nodesEditSEOPage',
            [
                'nodeId' => $alias->getNodeSource()->getNode()->getId(),
                'translationId' => $alias->getNodeSource()->getTranslation()->getId(),
            ]
        ).'#manage-aliases');

        $editForm->handleRequest($request);
        if ($editForm->isSubmitted() && $editForm->isValid()
            && $this->addViolations($editForm, $nodeSeoManager->checkUpdateAlias($actor, $alias, $copy->getAlias()))) {
            $nodeSeoManager->updateAlias($actor, $alias, $copy->getAlias());
            $this->addFlash('confirm', $this->translator->trans('url_alias.%alias%.updated', ['%alias%' => $alias->getAlias()]));

            return $redirection();
        }

        $deleteForm->handleRequest($request);
        if ($deleteForm->isSubmitted() && $deleteForm->isValid()) {
            $nodeSeoManager->removeAlias($actor, $alias);
            $this->addFlash('confirm', $this->translator->trans('url_alias.%alias%.deleted', ['%alias%' => $alias->getAlias()]));

            return $redirection();
        }

        $assignation['aliases'][] = [
            'alias' => $alias,
            'editForm' => $editForm->createView(),
            'deleteForm' => $deleteForm->createView(),
        ];

        return null;
    }

    private function handleAddRedirection(
        NodesSources $source,
        Request $request,
        array &$assignation,
        RedirectionManager $redirectionManager,
        Actor $actor,
    ): ?RedirectResponse {
        $redirection = new Redirection();
        $redirection->setRedirectNodeSource($source);
        $redirection->setType(Response::HTTP_MOVED_PERMANENTLY);

        $addForm = $this->formFactory->createNamed(
            'add_redirection',
            RedirectionType::class,
            $redirection,
            [
                'placeholder' => $this->generateUrl(
                    RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
                    [RouteObjectInterface::ROUTE_OBJECT => $source]
                ),
                'only_query' => true,
            ]
        );

        $addForm->handleRequest($request);
        if ($addForm->isSubmitted() && $addForm->isValid()) {
            $input = RedirectionInput::fromRedirection($redirection);
            if ($this->addViolations($addForm, $redirectionManager->checkCreate($actor, $input))) {
                $redirectionManager->create($actor, $input);

                return $this->redirect($this->generateUrl(
                    'nodesEditSEOPage',
                    [
                        'nodeId' => $source->getNode()->getId(),
                        'translationId' => $source->getTranslation()->getId(),
                    ]
                ).'#manage-redirections');
            }
        }

        if ($source->isReachable()) {
            $assignation['addRedirection'] = $addForm->createView();
        }

        return null;
    }

    private function handleSingleRedirection(
        Redirection $redirection,
        Request $request,
        array &$assignation,
        RedirectionManager $redirectionManager,
        Actor $actor,
    ): ?RedirectResponse {
        // Bound to a detached copy, validated by RedirectionManager: the stored redirection is changed by the
        // service only.
        $copy = (new Redirection())
            ->setQuery($redirection->getQuery())
            ->setRedirectUri($redirection->getRedirectUri())
            ->setType($redirection->getType())
            ->setRedirectNodeSource($redirection->getRedirectNodeSource());
        $editForm = $this->formFactory->createNamed(
            'edit_redirection_'.$redirection->getId(),
            RedirectionType::class,
            $copy,
            [
                'only_query' => true,
                'validation_groups' => false,
            ]
        );
        $deleteForm = $this->formFactory->createNamed('delete_redirection_'.$redirection->getId());
        $source = $redirection->getRedirectNodeSource();
        $back = fn (): RedirectResponse => $this->redirect($this->generateUrl(
            'nodesEditSEOPage',
            [
                'nodeId' => $source?->getNode()->getId(),
                'translationId' => $source?->getTranslation()->getId(),
            ]
        ).'#manage-redirections');

        $editForm->handleRequest($request);
        if ($editForm->isSubmitted() && $editForm->isValid()) {
            $input = RedirectionInput::fromRedirection($copy);
            if ($this->addViolations($editForm, $redirectionManager->checkUpdate($actor, $redirection, $input))) {
                $redirectionManager->update($actor, $redirection, $input);

                return $back();
            }
        }

        $deleteForm->handleRequest($request);
        if ($deleteForm->isSubmitted() && $deleteForm->isValid()) {
            $redirectionManager->delete($actor, $redirection);

            return $back();
        }
        $assignation['redirections'][] = [
            'redirection' => $redirection,
            'editForm' => $editForm->createView(),
            'deleteForm' => $deleteForm->createView(),
        ];

        return null;
    }
}
