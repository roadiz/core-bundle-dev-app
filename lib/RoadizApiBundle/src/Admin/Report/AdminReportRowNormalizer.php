<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminReportRow;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * A report item as its values, without JSON-LD identifier nor type: each report has its own item
 * shape, which the resource metadata cannot describe.
 *
 * @internal
 */
final class AdminReportRowNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    #[\Override]
    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        \assert($data instanceof AdminReportRow);

        // Sub-level: lists and maps of values are not API Platform collections.
        return $this->normalizer->normalize($data->values, $format, ['api_sub_level' => true] + $context);
    }

    #[\Override]
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AdminReportRow;
    }

    #[\Override]
    public function getSupportedTypes(?string $format): array
    {
        return [AdminReportRow::class => true];
    }
}
