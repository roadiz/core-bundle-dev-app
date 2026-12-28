<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Document\DocumentDeleter;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `DELETE /api/admin/documents/{id}`: DocumentDeleter (DocumentVoter::DELETE on the document and its raw document),
 * 204. A document still used is a warning of the dry run, not a refusal. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminDocument, JsonResponse|null>
 *
 * @internal
 */
final readonly class DocumentDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private DocumentDeleter $documentDeleter,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        if (!$data instanceof AdminDocument) {
            throw new \LogicException(\sprintf('Expected %s.', AdminDocument::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $document = $data->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => $this->documentDeleter->check($actor, $document),
            function () use ($actor, $document): null {
                $this->documentDeleter->delete($actor, $document);

                return null;
            },
        );
    }
}
