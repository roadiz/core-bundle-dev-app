<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Decorates `api_platform.state_processor.respond`: sends the AdminEtag of an operation declaring `roadiz_api.etag`
 * on a 200 or 201 answering an object of the operation class (not a dry run, not another output):
 *
 * - a Get: the ETag of the answered item;
 * - a write: the ETag of its item read again through its Get, with the same URI variables and query parameters, so
 *   that it equals the ETag of the next `GET` whatever the processor answers; none when the answer is another item
 *   (e.g. a created child, read with its own `GET`) or when its Get fails (item no longer readable, refused query).
 *
 * @implements ProcessorInterface<mixed, mixed>
 *
 * @internal
 */
final readonly class AdminEtagRespondProcessor implements ProcessorInterface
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
        $response = $this->decorated->process($data, $operation, $uriVariables, $context);
        $item = $context['original_data'] ?? null;
        $class = $operation->getClass();
        if (
            !$response instanceof Response
            || !\in_array($response->getStatusCode(), [200, 201], true)
            || null === $class
            || !$item instanceof $class
            || null === $get = $this->adminEtag->itemOperation($operation)
        ) {
            return $response;
        }
        if ($get === $operation) {
            $etag = $this->adminEtag->of($item, $get);
        } else {
            try {
                $current = $this->adminEtag->current($operation, $uriVariables, $context);
            } catch (HttpExceptionInterface) {
                // The write succeeded: an item no longer readable, or a query its Get refuses, only omits the ETag.
                return $response;
            }
            // Another item of the class (a creation under the item): its ETag is read with its own GET.
            if (
                null === $current
                || !$item instanceof AdminResourceInterface
                || !$current[0] instanceof AdminResourceInterface
                || $item->getEntity() !== $current[0]->getEntity()
            ) {
                return $response;
            }
            $etag = $current[1];
        }
        // Set before API Platform's AddHeadersProcessor, which keeps an existing ETag.
        $response->headers->set('ETag', $etag);

        return $response;
    }
}
