<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\OpenApi;

use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\Model\Tag;
use ApiPlatform\OpenApi\OpenApi;

/**
 * Describes the endpoints issuing personal API tokens (`/api/cli/`) in the administration documentation: they are
 * Symfony routes, unknown to API Platform.
 *
 * @internal
 */
final class CliTokenPaths
{
    private const string TAG = 'Authentication';
    private const string SCHEMA = 'IssuedApiToken';

    public static function addTo(OpenApi $openApi): OpenApi
    {
        $paths = $openApi->getPaths();
        $paths->addPath('/api/cli/token', new PathItem(post: self::operation(
            'cli_token',
            'Issues a personal API token from a username and a password.',
            'Copy the `token` of the response in **Authorize**: it is shown once.',
            [400 => 'Invalid option or body.', 401 => 'Invalid credentials, missing two-factor code or too many attempts.', 403 => 'The user has no back-office access.'],
            [
                'username' => ['type' => 'string'],
                'password' => ['type' => 'string', 'format' => 'password'],
                '_auth_code' => ['type' => 'string', 'description' => 'TOTP or backup code, required when the account has two-factor authentication enabled.'],
                'name' => ['type' => 'string', 'default' => 'CLI', 'minLength' => 1, 'maxLength' => 255],
                'readOnly' => ['type' => 'boolean', 'default' => false],
                'administration' => ['type' => 'boolean', 'default' => true, 'description' => '`false` issues a token without administration.'],
                'expiresIn' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Lifetime in days.'],
            ],
            ['username', 'password'],
            ['username' => 'jane', 'password' => '', 'name' => 'Swagger UI', 'readOnly' => true, 'expiresIn' => 1],
        )));
        $paths->addPath('/api/cli/token/exchange', new PathItem(post: self::operation(
            'cli_token_exchange',
            'Exchanges the authorization code of the browser login for a personal API token.',
            'The code is issued by `/rz-admin/cli/authorize` (PKCE), is valid once and for 60 seconds.',
            [400 => 'Invalid, expired or already used code.', 429 => 'Too many requests.'],
            [
                'code' => ['type' => 'string'],
                'code_verifier' => ['type' => 'string'],
                'redirect_uri' => ['type' => 'string', 'format' => 'uri', 'description' => 'The one given to the authorization page.'],
            ],
            ['code', 'code_verifier', 'redirect_uri'],
        )));
        $paths->addPath('/api/cli/token/rotate', new PathItem(post: self::operation(
            'cli_token_rotate',
            'Renews the token of a browser application.',
            'Exchanges the token of the `Authorization` header for a new one of the same session. Only for tokens created from a browser application (`"createdFrom": "web"`) without refresh cookie, on a site enabling `web_bearer_rotation`.',
            [401 => 'Expired, revoked or unknown token.', 403 => 'Rotation disabled on this site, or not the token of a browser application without refresh cookie.', 429 => 'Too many requests.'],
        )));
        $paths->addPath('/api/cli/token/refresh', new PathItem(post: self::operation(
            'cli_token_refresh',
            'Renews the token of a same-site browser application with its refresh cookie.',
            'Reads the HttpOnly cookie set by the code exchange, and replaces it. The `Origin` must be the one of an application declared in `web_cookie_redirect_uris`.',
            [401 => 'Missing, expired, revoked or unknown refresh cookie.', 403 => 'Not the origin of a declared application.', 429 => 'Too many requests.'],
        )->withSecurity([])));

        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();
        $schemas[self::SCHEMA] = new \ArrayObject([
            'type' => 'object',
            'properties' => [
                'token' => ['type' => 'string', 'description' => 'The secret, shown once.', 'examples' => ['rzp_…']],
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'readOnly' => ['type' => 'boolean'],
                'administration' => ['type' => 'boolean'],
                'createdFrom' => ['type' => 'string'],
                'expiresAt' => ['type' => 'string', 'format' => 'date-time'],
                'sessionExpiresAt' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'Only for a browser application.'],
            ],
            'required' => ['token', 'id', 'name', 'readOnly', 'administration', 'createdFrom', 'expiresAt', 'sessionExpiresAt'],
        ]);

        return $openApi
            ->withComponents($openApi->getComponents()->withSchemas($schemas))
            // First of the page: a token comes before any other request.
            ->withTags([new Tag(self::TAG, 'Personal API tokens. The other ones of the current user are in AdminApiToken.'), ...$openApi->getTags()]);
    }

    /**
     * @param array<int, string>                  $errors
     * @param array<string, array<string, mixed>> $properties no request body when empty
     * @param list<string>                        $required
     * @param array<string, mixed>|null           $example
     */
    private static function operation(string $id, string $summary, string $description, array $errors, array $properties = [], array $required = [], ?array $example = null): Operation
    {
        $responses = [201 => new Response('Token issued', new \ArrayObject([
            'application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.self::SCHEMA])),
        ]))];
        foreach ($errors as $status => $error) {
            $responses[$status] = new Response($error, new \ArrayObject([
                'application/problem+json' => new MediaType(new \ArrayObject(['type' => 'object'])),
            ]));
        }

        return new Operation(
            operationId: $id,
            tags: [self::TAG],
            responses: $responses,
            summary: $summary,
            description: $description,
            requestBody: [] === $properties ? null : new RequestBody('', new \ArrayObject([
                'application/json' => new MediaType(new \ArrayObject(['type' => 'object', 'properties' => $properties, 'required' => $required]), $example),
            ]), true),
            // Without body, the token of the Authorization header is the credential.
            security: [] === $properties ? null : [],
        );
    }
}
