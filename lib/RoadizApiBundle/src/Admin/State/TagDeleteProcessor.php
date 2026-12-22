<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `DELETE /api/admin/tags/{id}`: TagManager::delete, the tag and its descendants (tagged nodes are kept), 204. See
 * AdminDryRun.
 *
 * @implements ProcessorInterface<AdminTag, JsonResponse|null>
 *
 * @internal
 */
final readonly class TagDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TagManager $tagManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        if (!$data instanceof AdminTag) {
            throw new \LogicException(\sprintf('Expected %s.', AdminTag::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $tag = $data->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => $this->tagManager->checkDelete($actor, $tag),
            function () use ($actor, $tag): null {
                $this->tagManager->delete($actor, $tag);

                return null;
            },
        );
    }
}
