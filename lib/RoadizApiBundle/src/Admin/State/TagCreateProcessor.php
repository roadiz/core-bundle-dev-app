<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTagInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Tag\TagInput;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/tags` (root) and `POST /api/admin/tags/{id}/children` (under a readable parent): TagManager::create,
 * 201 with the new tag. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminTagInput, AdminTag|JsonResponse>
 *
 * @internal
 */
final readonly class TagCreateProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TagManager $tagManager,
        private AdminDocumentNormalizer $documentNormalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminTag|JsonResponse
    {
        if (!$data instanceof AdminTagInput) {
            throw new \LogicException(\sprintf('Expected %s.', AdminTagInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $previous = $context['previous_data'] ?? null;
        $parent = $previous instanceof AdminTag ? $previous->getEntity() : null;
        $input = new TagInput($data->tagName, $data->visible, $data->locked, $data->color, $data->childrenOrder, $data->childrenOrderDirection);

        return AdminDryRun::run(
            $context,
            fn () => $this->tagManager->checkCreate($actor, $input, $parent),
            fn () => AdminTag::fromEntity($this->tagManager->create($actor, $input, $parent), $this->documentNormalizer),
        );
    }
}
