<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\NodeStatusTransitioner;
use RZ\Roadiz\CoreBundle\Node\NodeTagger;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use RZ\Roadiz\RozierBundle\Security\LocalPath;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilder;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Twig\Error\RuntimeError;

trait NodeBulkActionTrait
{
    private function handleTagNodesForm(Request $request, FormInterface $tagNodesForm, NodeTagger $nodeTagger, TagManager $tagManager, Actor $actor): ?Response
    {
        $tagNodesForm->handleRequest($request);
        if ($tagNodesForm->isSubmitted() && $tagNodesForm->isValid()) {
            $data = $tagNodesForm->getData();

            $submitTag = $tagNodesForm->get('submitTag');
            $submitUntag = $tagNodesForm->get('submitUntag');
            if ($submitTag instanceof ClickableInterface && $submitTag->isClicked()) {
                $msg = $this->tagNodes($data, $nodeTagger, $tagManager, $actor);
            } elseif ($submitUntag instanceof ClickableInterface && $submitUntag->isClicked()) {
                $msg = $this->untagNodes($data, $nodeTagger, $actor);
            } else {
                $msg = $this->translator->trans('wrong.request');
            }

            // NodeTagger writes the history of each node.
            $this->addFlash('confirm', $msg);

            return $this->redirectToRoute(
                $request->attributes->get('_route'),
                $request->attributes->get('_route_params'),
            );
        }

        return null;
    }

    /**
     * @throws RuntimeError
     */
    public function bulkDeleteAction(Request $request, NodeStatusTransitioner $nodeStatusTransitioner, Actor $actor): Response
    {
        if (empty($request->get('deleteForm')['nodesIds'])) {
            throw new ResourceNotFoundException();
        }

        $assignation = [];

        $nodesIds = trim((string) $request->get('deleteForm')['nodesIds']);
        $nodesIds = \json_decode($nodesIds, true, flags: JSON_THROW_ON_ERROR);
        $nodesIds = array_filter($nodesIds);

        /** @var Node[] $nodes */
        $nodes = $this->allStatusesNodeRepository->findBy([
            'id' => $nodesIds,
        ]);

        if (0 === count($nodes)) {
            throw new ResourceNotFoundException();
        }

        foreach ($nodes as $node) {
            $this->denyAccessUnlessGranted(NodeVoter::DELETE, $node);
        }

        $form = $this->buildBulkDeleteForm(
            $request->get('deleteForm')['referer'],
            $nodesIds
        );
        $form->handleRequest($request);
        if ($request->get('confirm') && $form->isSubmitted() && $form->isValid()) {
            $msg = $this->bulkDeleteNodes($form->getData(), $nodeStatusTransitioner, $actor);
            $this->addFlash('confirm', $msg);

            if (!empty($form->getData()['referer'])) {
                return $this->redirect($form->getData()['referer']);
            }

            return $this->redirectToRoute('nodesHomePage');
        }

        $assignation['nodes'] = $nodes;
        $assignation['form'] = $form->createView();

        if (!empty($request->get('deleteForm')['referer'])) {
            $assignation['referer'] = $request->get('deleteForm')['referer'];
        }

        return $this->render('@RoadizRozier/nodes/bulkDelete.html.twig', $assignation);
    }

    /**
     * @throws RuntimeError
     */
    public function bulkStatusAction(Request $request, NodeStatusTransitioner $nodeStatusTransitioner, Actor $actor): Response
    {
        if (empty($request->get('statusForm')['nodesIds'])) {
            throw new ResourceNotFoundException();
        }

        $assignation = [];

        $nodesIds = trim((string) $request->get('statusForm')['nodesIds']);
        $nodesIds = \json_decode($nodesIds, true, flags: JSON_THROW_ON_ERROR);
        $nodesIds = array_filter($nodesIds);

        /** @var Node[] $nodes */
        $nodes = $this->allStatusesNodeRepository
            ->findBy([
                'id' => $nodesIds,
            ]);

        if (0 === count($nodes)) {
            throw new ResourceNotFoundException();
        }

        foreach ($nodes as $node) {
            $this->denyAccessUnlessGranted(NodeVoter::EDIT_STATUS, $node);
        }

        $form = $this->buildBulkStatusForm(
            $request->get('statusForm')['referer'],
            $nodesIds,
            (string) $request->get('statusForm')['status']
        );
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $msg = $this->bulkStatusNodes($form->getData(), $nodeStatusTransitioner, $actor);
            $this->addFlash('confirm', $msg);

            if (!empty($form->getData()['referer'])) {
                return $this->redirect($form->getData()['referer']);
            }

            return $this->redirectToRoute('nodesHomePage');
        }

        $assignation['nodes'] = $nodes;
        $assignation['form'] = $form->createView();

        if (!empty($request->get('statusForm')['referer'])) {
            $assignation['referer'] = $request->get('statusForm')['referer'];
        }

        return $this->render('@RoadizRozier/nodes/bulkStatus.html.twig', $assignation);
    }

    private function buildBulkDeleteForm(
        ?string $referer = null,
        array $nodesIds = [],
    ): FormInterface {
        /** @var FormBuilder $builder */
        $builder = $this->formFactory
            ->createNamedBuilder('deleteForm')
            ->add('nodesIds', HiddenType::class, [
                'data' => json_encode($nodesIds, flags: JSON_THROW_ON_ERROR),
                'attr' => ['class' => 'bulk-form-value'],
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ]);

        if (LocalPath::isLocal($referer)) {
            $builder->add('referer', HiddenType::class, [
                'data' => $referer,
            ]);
        }

        return $builder->getForm();
    }

    private function bulkDeleteNodes(array $data, NodeStatusTransitioner $nodeStatusTransitioner, Actor $actor): string
    {
        if (!empty($data['nodesIds'])) {
            $nodesIds = trim((string) $data['nodesIds']);
            $nodesIds = \json_decode($nodesIds, true, flags: JSON_THROW_ON_ERROR);
            $nodesIds = array_filter($nodesIds);

            /** @var Node[] $nodes */
            $nodes = $this->allStatusesNodeRepository
                ->findBy([
                    'id' => $nodesIds,
                ]);

            $nodeStatusTransitioner->applyMany($actor, $nodes, 'delete', true);

            return $this->translator->trans('nodes.bulk.deleted');
        }

        return $this->translator->trans('wrong.request');
    }

    private function bulkStatusNodes(array $data, NodeStatusTransitioner $nodeStatusTransitioner, Actor $actor): string
    {
        if (!empty($data['nodesIds'])) {
            $nodesIds = \json_decode((string) $data['nodesIds'], true, flags: JSON_THROW_ON_ERROR);
            $nodesIds = array_filter($nodesIds);

            /** @var Node[] $nodes */
            $nodes = $this->allStatusesNodeRepository
                ->findBy([
                    'id' => $nodesIds,
                ])
            ;

            $warnings = $nodeStatusTransitioner->checkMany($actor, $nodes, (string) $data['status'])->warnings;
            $nodeStatusTransitioner->applyMany($actor, $nodes, (string) $data['status']);
            foreach ($warnings as $warning) {
                $this->addFlash('warning', $warning);
            }

            return $this->translator->trans('nodes.bulk.status.changed');
        }

        return $this->translator->trans('wrong.request');
    }

    private function buildBulkTagForm(): FormInterface
    {
        /** @var FormBuilder $builder */
        $builder = $this->formFactory
            ->createNamedBuilder('tagForm')
            ->add('nodesIds', HiddenType::class, [
                'attr' => ['class' => 'bulk-form-value'],
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ])
            ->add('tagsPaths', TextType::class, [
                'label' => false,
                'attr' => [
                    'class' => 'rz-tag-autocomplete',
                    'placeholder' => 'list.tags.to_link.or_unlink',
                ],
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ])
            ->add('submitTag', SubmitType::class, [
                'label' => 'link.tags',
                'attr' => [
                    'class' => 'uk-button uk-button-primary',
                    'title' => 'link.tags',
                    'data-uk-tooltip' => '{animation:true}',
                ],
            ])
            ->add('submitUntag', SubmitType::class, [
                'label' => 'unlink.tags',
                'attr' => [
                    'class' => 'uk-button',
                    'title' => 'unlink.tags',
                    'data-uk-tooltip' => '{animation:true}',
                ],
            ])
        ;

        return $builder->getForm();
    }

    private function tagNodes(array $data, NodeTagger $nodeTagger, TagManager $tagManager, Actor $actor): string
    {
        if (empty($data['tagsPaths']) || empty($data['nodesIds'])) {
            return $this->translator->trans('nodes.bulk.not_tagged');
        }
        $nodes = $this->bulkTagNodes($data);
        // Nodes are voted before any missing tag is created.
        $nodeTagger->checkMany($actor, $nodes, []);
        // Only tag managers can create missing tags, others can link existing ones.
        $canCreateTags = $this->isGranted('ROLE_ACCESS_TAGS');
        $tagRepository = $this->managerRegistry->getRepository(Tag::class);
        if ($canCreateTags) {
            // Every path is checked before any tag is created: each creation commits on its own.
            foreach ($this->bulkTagPaths($data) as $path) {
                if (!$tagManager->checkFindOrCreateByPath($actor, $path)->isValid()) {
                    return $this->translator->trans('nodes.bulk.not_tagged');
                }
            }
        }
        $tags = [];
        try {
            foreach ($this->bulkTagPaths($data) as $path) {
                $tag = $canCreateTags ? $tagManager->findOrCreateByPath($actor, $path) : $tagRepository->findByPath($path);
                if (null !== $tag) {
                    $tags[] = $tag;
                }
            }
        } catch (ValidationFailedException) {
            return $this->translator->trans('nodes.bulk.not_tagged');
        }
        $nodeTagger->applyMany($actor, $nodes, $tags);

        return $this->translator->trans('nodes.bulk.tagged');
    }

    private function untagNodes(array $data, NodeTagger $nodeTagger, Actor $actor): string
    {
        if (empty($data['tagsPaths']) || empty($data['nodesIds'])) {
            return $this->translator->trans('nodes.bulk.not_untagged');
        }
        $nodes = $this->bulkTagNodes($data);
        $tagRepository = $this->managerRegistry->getRepository(Tag::class);
        $tags = [];
        foreach ($this->bulkTagPaths($data) as $path) {
            $tag = $tagRepository->findByPath($path);
            if (null !== $tag) {
                $tags[] = $tag;
            }
        }
        $nodeTagger->applyMany($actor, $nodes, [], $tags);

        return $this->translator->trans('nodes.bulk.untagged');
    }

    /**
     * @return list<Node>
     */
    private function bulkTagNodes(array $data): array
    {
        $nodesIds = \json_decode((string) $data['nodesIds'], true, flags: JSON_THROW_ON_ERROR);

        return $this->allStatusesNodeRepository->findByIds(array_filter(\is_array($nodesIds) ? $nodesIds : []));
    }

    /**
     * @return list<string>
     */
    private function bulkTagPaths(array $data): array
    {
        return array_values(array_filter(explode(',', (string) $data['tagsPaths'])));
    }

    private function buildBulkStatusForm(
        ?string $referer = null,
        array $nodesIds = [],
        string $status = 'reject',
    ): FormInterface {
        /** @var FormBuilder $builder */
        $builder = $this->formFactory
            ->createNamedBuilder('statusForm')
            ->add('nodesIds', HiddenType::class, [
                'attr' => ['class' => 'bulk-form-value'],
                'data' => json_encode($nodesIds, flags: JSON_THROW_ON_ERROR),
                'constraints' => [
                    new NotBlank(),
                    new NotNull(),
                ],
            ])
            ->add('status', ChoiceType::class, [
                'label' => false,
                'data' => $status,
                'choices' => [
                    NodeStatus::DRAFT->getLabel() => 'reject',
                    NodeStatus::PENDING->getLabel() => 'review',
                    NodeStatus::PUBLISHED->getLabel() => 'publish',
                    NodeStatus::ARCHIVED->getLabel() => 'archive',
                ],
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ])
        ;

        if (LocalPath::isLocal($referer)) {
            $builder->add('referer', HiddenType::class, [
                'data' => $referer,
            ]);
        }

        return $builder->getForm();
    }
}
