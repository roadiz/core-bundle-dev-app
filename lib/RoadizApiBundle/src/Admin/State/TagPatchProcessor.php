<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Tag\TagInput;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `PATCH /api/admin/tags/{id}`: a merge-patch of the tag settings (AdminMergePatch), TagManager::update, 200 with the
 * tag. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminTag, AdminTag|JsonResponse>
 *
 * @internal
 */
final readonly class TagPatchProcessor implements ProcessorInterface
{
    private const array FIELDS = ['tagName', 'visible', 'locked', 'color', 'childrenOrder', 'childrenOrderDirection'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TagManager $tagManager,
        private AdminMergePatch $mergePatch,
        private AdminDocumentNormalizer $documentNormalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminTag|JsonResponse
    {
        if (!$data instanceof AdminTag) {
            throw new \LogicException(\sprintf('Expected %s.', AdminTag::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $tag = $data->getEntity();
        $input = $this->mergePatch->apply(TagInput::fromTag($tag), AdminMergePatch::body($context['request'] ?? null), self::FIELDS);

        return AdminDryRun::run(
            $context,
            fn () => $this->tagManager->checkUpdate($actor, $tag, $input),
            fn () => AdminTag::fromEntity($this->tagManager->update($actor, $tag, $input), $this->documentNormalizer),
        );
    }
}
