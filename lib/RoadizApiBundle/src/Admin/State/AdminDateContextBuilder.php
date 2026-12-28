<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\SerializerContextBuilderInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

/**
 * Dates of the bodies of administration operations, in the time zone of the server whatever their offset: Doctrine
 * stores dates as they are, without converting them. AdminMergePatch uses the same context.
 *
 * @internal
 */
#[AsDecorator('api_platform.serializer.context_builder')]
final readonly class AdminDateContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        private SerializerContextBuilderInterface $decorated,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public static function dateContext(): array
    {
        return [
            DateTimeNormalizer::TIMEZONE_KEY => date_default_timezone_get(),
            DateTimeNormalizer::FORCE_TIMEZONE_KEY => true,
        ];
    }

    #[\Override]
    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);
        $operation = $context['operation'] ?? null;

        return !$normalization && $operation instanceof Operation && true === ($operation->getExtraProperties()['roadiz_api.admin'] ?? null)
            ? [...$context, ...self::dateContext()]
            : $context;
    }
}
