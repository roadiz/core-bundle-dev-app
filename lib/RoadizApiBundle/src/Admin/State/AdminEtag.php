<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use RZ\Roadiz\ApiBundle\Admin\Metadata\AdminConventionsResourceMetadataCollectionFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Strong ETag of an admin item, for operations declaring `roadiz_api.etag: {item: <Get name>}` (see
 * AdminConventionsResourceMetadataCollectionFactory): a hash of the item normalized in `json` in the context of its
 * Get operation, whatever the response format and `properties[]`. It depends on what the user may read, and on the
 * query parameters the Get provider reads (e.g. `locale`).
 *
 * AdminEtagRespondProcessor sends it with the Get (200) and with the writes answering their own item (200, 201),
 * computed on the item read again through its Get; AdminIfMatchProcessor checks `If-Match` before the write. The
 * check and the write are not atomic (no lock): two simultaneous writes with the same valid ETag may both succeed.
 *
 * @internal
 */
final readonly class AdminEtag
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        private NormalizerInterface $normalizer,
        private AdminItem $adminItem,
    ) {
    }

    /**
     * The Get operation providing the item of the operation, null without ETag.
     */
    public function itemOperation(Operation $operation): ?HttpOperation
    {
        $item = $operation->getExtraProperties()[AdminConventionsResourceMetadataCollectionFactory::ETAG]['item'] ?? null;
        $class = $operation->getClass();
        if (!\is_string($item) || null === $class) {
            return null;
        }
        $get = $item === $operation->getName() ? $operation : $this->resourceMetadataCollectionFactory->create($class)->getOperation($item);

        return $get instanceof HttpOperation ? $get : null;
    }

    /**
     * `"<base64url(sha256(json))>"`, 22 characters, without the top-level properties the Get ignores
     * (`roadiz_api.etag: {ignore: [<property>…]}`: values computed at read time, such as signed URLs).
     */
    public function of(object $item, HttpOperation $get): string
    {
        $data = $this->normalizer->normalize($item, 'json', [
            ...$get->getNormalizationContext() ?? [],
            'operation' => $get,
            'operation_name' => $get->getName(),
            'resource_class' => $get->getClass(),
        ]);
        $ignore = $get->getExtraProperties()[AdminConventionsResourceMetadataCollectionFactory::ETAG]['ignore'] ?? [];
        if (\is_array($data) && \is_array($ignore)) {
            $data = array_diff_key($data, array_flip($ignore));
        }
        $hash = base64_encode(hash('sha256', json_encode($data, \JSON_THROW_ON_ERROR), true));

        return '"'.substr(strtr($hash, '+/', '-_'), 0, 22).'"';
    }

    /**
     * The current ETag of the item of a write, as its Get operation provides it with the same URI variables and query
     * parameters, null when the operation has no ETag.
     *
     * @param array<string, mixed> $uriVariables URI variables of the write
     * @param array<string, mixed> $context      processor context
     *
     * @return array{object, string}|null the item and its ETag
     *
     * @throws NotFoundHttpException when the Get provider does not find the item
     */
    public function current(Operation $operation, array $uriVariables, array $context): ?array
    {
        $get = $this->itemOperation($operation);
        if (null === $get) {
            return null;
        }
        $item = $this->adminItem->get(
            (string) $get->getClass(),
            (string) $get->getName(),
            array_intersect_key($uriVariables, $get->getUriVariables() ?? []),
            $context
        );

        return [$item, $this->of($item, $get)];
    }

    /**
     * Refuses the write (412) when it sends an `If-Match` header matching neither the current ETag of its item nor
     * `*`, or when the item is gone. Without header or ETag, the write goes on (last write wins).
     *
     * @param array<string, mixed> $uriVariables URI variables of the write
     * @param array<string, mixed> $context      processor context
     *
     * @throws PreconditionFailedHttpException
     */
    public function assertIfMatch(Operation $operation, array $uriVariables, array $context): void
    {
        $request = $context['request'] ?? null;
        if (!$request instanceof Request || $request->isMethodSafe() || null === $header = $request->headers->get('If-Match')) {
            return;
        }
        try {
            $current = $this->current($operation, $uriVariables, $context);
        } catch (NotFoundHttpException) {
            // The write read its own item (404 unless readable): its Get no longer finds it (RFC 9110, 13.1.1).
            throw new PreconditionFailedHttpException('The item no longer exists (If-Match).');
        }
        if (null === $current || '*' === trim($header)) {
            return;
        }
        foreach (explode(',', $header) as $etag) {
            // A proxy compressing the response may have weakened the ETag (W/).
            if (preg_replace('#^W/#', '', trim($etag)) === $current[1]) {
                return;
            }
        }

        throw new PreconditionFailedHttpException('The item has changed since it was read: read it again (If-Match).');
    }
}
