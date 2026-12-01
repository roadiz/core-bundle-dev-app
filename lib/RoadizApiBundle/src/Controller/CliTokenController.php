<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Route of `POST /api/cli/token`, needed because the router runs before the firewall. The
 * `json_login` authenticator of the `api_cli` firewall answers every JSON request: this
 * controller is only reached by a request it does not support (no JSON content type).
 */
#[AsController]
final readonly class CliTokenController
{
    public function __invoke(): Response
    {
        return new JsonResponse(
            ['error' => 'Send a JSON body (Content-Type: application/json) with "username" and "password".'],
            Response::HTTP_BAD_REQUEST,
        );
    }
}
