<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Write processors with `?dryRun=1`: only the check runs, a 422 with its violations or a 200 with the planned
 * `changes` and `warnings`; otherwise the write runs. A ValidationFailedException becomes a 422 problem+json.
 */
final class AdminDryRun
{
    /**
     * @template T
     *
     * @param array<string, mixed>    $context processor context
     * @param \Closure(): CheckResult $check
     * @param \Closure(): T           $write
     *
     * @return T|JsonResponse
     *
     * @throws ValidationException when the check or the write has violations
     */
    public static function run(array $context, \Closure $check, \Closure $write): mixed
    {
        try {
            if (!self::isDryRun($context)) {
                return $write();
            }
            $result = $check();
            $result->throwIfInvalid(null);

            return self::response($result);
        } catch (ValidationFailedException $exception) {
            throw new ValidationException($exception->getViolations());
        }
    }

    /**
     * Whether the request asks for a dry run.
     *
     * @param array<string, mixed> $context processor context
     */
    public static function isDryRun(array $context): bool
    {
        $request = $context['request'] ?? null;

        return $request instanceof Request && '1' === $request->query->get('dryRun');
    }

    /**
     * A 200 with the `changes` and `warnings` of a check.
     */
    public static function response(CheckResult $result): JsonResponse
    {
        return new JsonResponse(['changes' => (object) $result->changes, 'warnings' => $result->warnings]);
    }
}
