<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;

/**
 * Decorates `api_platform.state_processor.write`: checks the `If-Match` header of a write declaring `roadiz_api.etag`
 * (AdminEtag::assertIfMatch) before its processor runs, dry runs included. It runs after `security` and
 * `securityPostDenormalize`: an item the user may not read stays a 404, never a 412.
 *
 * @implements ProcessorInterface<mixed, mixed>
 *
 * @internal
 */
final readonly class AdminIfMatchProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $decorated
     */
    public function __construct(
        private ProcessorInterface $decorated,
        private AdminEtag $adminEtag,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $this->adminEtag->assertIfMatch($operation, $uriVariables, $context);

        return $this->decorated->process($data, $operation, $uriVariables, $context);
    }
}
