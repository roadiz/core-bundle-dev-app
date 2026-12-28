<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * RFC 7807 error of the administration and CLI surfaces, for responses not rendered by
 * API Platform. Same `type` as API Platform errors (`/errors/{status}`).
 */
final class ProblemJsonResponse extends JsonResponse
{
    public const string CONTENT_TYPE = 'application/problem+json';

    /**
     * @param array<string, string|string[]> $headers
     * @param array<string, mixed>           $extensions RFC 7807 extension members, after the standard ones
     */
    public function __construct(int $status, ?string $detail = null, array $headers = [], array $extensions = [])
    {
        $title = Response::$statusTexts[$status] ?? 'An error occurred';
        parent::__construct([
            'type' => '/errors/'.$status,
            'title' => $title,
            'status' => $status,
            'detail' => $detail ?? $title,
        ] + $extensions, $status, ['Content-Type' => self::CONTENT_TYPE] + $headers);
    }
}
