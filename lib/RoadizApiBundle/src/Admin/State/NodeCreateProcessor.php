<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeCreationInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * `POST /api/admin/nodes` (root) and `POST /api/admin/nodes/{id}/children` (under a readable parent): NodeCreator,
 * 201 with the new node. An unknown node-type or locale is a 422, an unreadable sibling a 404. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeCreationInput, AdminNode|JsonResponse>
 *
 * @internal
 */
final readonly class NodeCreateProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeCreator $nodeCreator,
        private NodeTypes $nodeTypes,
        private TranslationRepository $translationRepository,
        private AdminNodeReferences $nodeReferences,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse
    {
        if (!$data instanceof AdminNodeCreationInput) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNodeCreationInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $previous = $context['previous_data'] ?? null;
        $input = $this->input($data, $previous instanceof AdminNode ? $previous->getEntity() : null);

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeCreator->check($actor, $input),
            function () use ($actor, $input): AdminNode {
                $node = $this->nodeCreator->create($actor, $input)->getNode();

                return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
            },
        );
    }

    private function input(AdminNodeCreationInput $data, ?Node $parent): NodeCreationInput
    {
        $nodeType = $this->nodeTypes->get($data->nodeType);
        $translation = null !== $data->locale
            ? $this->translationRepository->findOneBy(['locale' => $data->locale])
            : $this->translationRepository->findDefault();
        $violations = new ConstraintViolationList();
        if (null === $nodeType) {
            $violations->add(new ConstraintViolation(\sprintf('Unknown node-type "%s", see /api/admin/node_types.', $data->nodeType), null, [], $data, 'nodeType', $data->nodeType));
        }
        if (null === $translation) {
            $violations->add(new ConstraintViolation(\sprintf('Unknown locale "%s", see /api/admin/translations.', $data->locale), null, [], $data, 'locale', $data->locale));
        }
        if (null === $nodeType || null === $translation) {
            throw new ValidationException($violations);
        }

        $placement = $data->placement;
        $sibling = null !== $placement?->sibling ? $this->nodeReferences->get($placement->sibling) : null;
        $node = null;
        // Flags other than the defaults go through a prepared node, as with the back-office form.
        if (true === $data->hideChildren || true === $data->locked) {
            $node = (new Node())->setHideChildren(true === $data->hideChildren)->setLocked(true === $data->locked);
        }

        return new NodeCreationInput(
            $nodeType,
            $translation,
            $parent,
            $data->title,
            node: $node,
            visible: $data->visible,
            placement: match ($placement?->position) {
                null => null,
                PositionPlacement::FIRST => PositionPlacement::first(),
                PositionPlacement::BEFORE => PositionPlacement::before($sibling ?? throw new \LogicException('Validated sibling.')),
                PositionPlacement::AFTER => PositionPlacement::after($sibling ?? throw new \LogicException('Validated sibling.')),
                default => PositionPlacement::last(),
            },
        );
    }
}
