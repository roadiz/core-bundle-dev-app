<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminTagReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTagMoveInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/tags/{id}/move`: TagManager::move, 200 with the tag. An unreadable parent or sibling is a 404. See
 * AdminDryRun.
 *
 * @implements ProcessorInterface<AdminTagMoveInput, AdminTag|JsonResponse>
 *
 * @internal
 */
final readonly class TagMoveProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TagManager $tagManager,
        private AdminTagReferences $tagReferences,
        private AdminDocumentNormalizer $documentNormalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminTag|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminTagMoveInput || !$previous instanceof AdminTag) {
            throw new \LogicException(\sprintf('Expected %s on a tag.', AdminTagMoveInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $tag = $previous->getEntity();
        $parent = $tag->getParent();
        /** @var LeafMoveInput<Tag> $input */
        $input = new LeafMoveInput(
            match ($data->parent) {
                AdminTagMoveInput::CURRENT_PARENT => $parent instanceof Tag ? $parent : null,
                null => null,
                default => $this->tagReferences->get($data->parent),
            },
            $data->position,
            null !== $data->after ? $this->tagReferences->get($data->after) : null,
            null !== $data->before ? $this->tagReferences->get($data->before) : null,
        );

        return AdminDryRun::run(
            $context,
            fn () => $this->tagManager->checkMove($actor, $tag, $input),
            fn () => AdminTag::fromEntity($this->tagManager->move($actor, $tag, $input), $this->documentNormalizer),
        );
    }
}
