<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Validator\Exception\ValidationException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * RFC 7396 merge-patch of a Core input (`XInput::fromX($entity)`), for write processors declaring
 * `deserialize: false` (the raw body tells an absent property from a `null` one), before the Core service checks and
 * applies the input:
 *
 * - only the allowed `$fields` are written, any other key is ignored (unknown, read-only, or a reference the
 *   processor resolves itself: readable, else 404);
 * - `null` clears a nullable property, else 422; an object or array value replaces the property as a whole;
 * - values are denormalized as JSON by the serializer: dates (any `DateTime` format, converted to the time zone of the
 *   server, as Doctrine stores them without converting them), backed enums by value, scalar
 *   types without coercion; a mismatch is a 422 problem+json with a violation per property.
 *
 * The node settings `PATCH` (`null` = unchanged) predates it and keeps its documented contract.
 */
final readonly class AdminMergePatch
{
    public function __construct(
        private DenormalizerInterface $denormalizer,
    ) {
    }

    /**
     * The JSON object of the request body, `[]` without a request.
     *
     * @return array<string, mixed>
     *
     * @throws BadRequestHttpException when the body is not a JSON object
     */
    public static function body(?Request $request): array
    {
        try {
            $patch = $request?->toArray() ?? [];
        } catch (JsonException) {
            throw new BadRequestHttpException('The body must be a JSON object.');
        }
        foreach (array_keys($patch) as $field) {
            if (!\is_string($field)) {
                throw new BadRequestHttpException('The body must be a JSON object.');
            }
        }

        /* @var array<string, mixed> $patch */
        return $patch;
    }

    /**
     * @template T of object
     *
     * @param T                    $input  the Core input, filled with the current values
     * @param array<string, mixed> $patch  the merge-patch, see body()
     * @param list<string>         $fields the writable properties of $input
     *
     * @return T $input, patched
     *
     * @throws ValidationException when a value does not fit its property
     */
    public function apply(object $input, array $patch, array $fields): object
    {
        try {
            $this->denormalizer->denormalize($patch, $input::class, 'json', [
                AbstractNormalizer::OBJECT_TO_POPULATE => $input,
                AbstractNormalizer::ATTRIBUTES => $fields,
                ...AdminDateContextBuilder::dateContext(),
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
        } catch (PartialDenormalizationException $exception) {
            $violations = new ConstraintViolationList();
            foreach ($exception->getErrors() as $error) {
                $path = (string) $error->getPath();
                $value = $patch[$path] ?? null;
                $violations->add(new ConstraintViolation($this->message($input, $path, $patch, $error->getExpectedTypes() ?? []), null, [], $patch, $path, $value));
            }

            throw new ValidationException($violations);
        }

        return $input;
    }

    /**
     * A 422 with one violation, for a property the processor resolves itself. The invalid value is not attached to it:
     * it may be a secret.
     */
    public static function invalid(string $path, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([new ConstraintViolation($message, null, [], null, $path, null)]));
    }

    /**
     * @param array<string, mixed> $patch
     * @param array<string>        $expectedTypes
     */
    private function message(object $input, string $path, array $patch, array $expectedTypes): string
    {
        if (\array_key_exists($path, $patch) && null === $patch[$path]) {
            return 'This value should not be null.';
        }
        $type = property_exists($input, $path) ? (new \ReflectionProperty($input, $path))->getType() : null;
        $class = $type instanceof \ReflectionNamedType ? $type->getName() : '';
        if (is_subclass_of($class, \BackedEnum::class)) {
            return \sprintf('This value should be one of: %s.', implode(', ', array_map(
                fn (\BackedEnum $case) => json_encode($case->value, \JSON_THROW_ON_ERROR),
                $class::cases()
            )));
        }
        if (is_a($class, \DateTimeInterface::class, true)) {
            return 'This value is not a valid datetime.';
        }

        return \sprintf('This value should be of type %s.', implode('|', $expectedTypes));
    }
}
