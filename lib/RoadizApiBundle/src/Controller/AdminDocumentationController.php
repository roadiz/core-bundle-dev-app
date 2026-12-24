<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\SecurityScheme;
use ApiPlatform\OpenApi\Model\Server;
use ApiPlatform\OpenApi\OpenApi;
use RZ\Roadiz\ApiBundle\OpenApi\CliTokenPaths;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Documentation of the administration operations for logged-in back-office users (firewall `main`): Swagger UI on
 * `/rz-admin/api/docs`, OpenAPI document on `/rz-admin/api/docs.jsonopenapi`.
 *
 * The session only opens the page: requests sent from it need a personal API token, as `/api/admin/` ignores cookies.
 * API clients read the same document with their token on `/api/admin/docs.jsonopenapi` (firewall `api_admin`).
 *
 * @internal
 */
final class AdminDocumentationController extends AbstractController
{
    public function __construct(
        private readonly NormalizerInterface $normalizer,
        private readonly ?OpenApiFactoryInterface $openApiFactory = null,
    ) {
    }

    public function __invoke(Request $request, string $_format): Response
    {
        $this->denyAccessUnlessGranted('ROLE_BACKEND_USER');
        if (null === $this->openApiFactory) {
            throw $this->createNotFoundException('OpenAPI support is disabled.');
        }

        $specification = $this->normalizer->normalize($this->document(($this->openApiFactory)(), $request), 'json');
        $response = 'html' === $_format
            ? $this->render('@RoadizApi/admin/docs.html.twig', ['specification' => $specification])
            : new JsonResponse($specification, headers: ['Content-Type' => 'application/vnd.openapi+json']);

        $response->headers->set('Cache-Control', 'no-store, private');
        // Keep this Cache-Control: the session listener would otherwise replace it.
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }

    private function document(OpenApi $openApi, Request $request): OpenApi
    {
        return CliTokenPaths::addTo($openApi)
            ->withInfo(
                $openApi->getInfo()
                    ->withTitle($openApi->getInfo()->getTitle().' - Administration API')
                    ->withVersion(RoadizApiBundle::API_VERSION)
                    ->withDescription(\sprintf(
                        'Requests need a personal API token (`rzp_…`), the back-office session is not enough: issue one with `POST /api/cli/token` below or on the [token page](%s), then paste it in **Authorize**.',
                        $this->generateUrl('roadiz_api_cli_tokens'),
                    )),
            )
            ->withServers([new Server($request->getBaseUrl() ?: '/')])
            ->withComponents($openApi->getComponents()->withSecuritySchemes(new \ArrayObject([
                'ApiToken' => new SecurityScheme(type: 'http', description: 'Personal API token (rzp_…)', scheme: 'bearer'),
            ])))
            ->withSecurity([['ApiToken' => []]]);
    }
}
