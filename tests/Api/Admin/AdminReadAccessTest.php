<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Zenstruck\Foundry\Test\Factories;

/**
 * Access matrix of the current actor and subject-less resources: persona × operation ⇒ status.
 * Errors are problem+json documents, never stored by a cache.
 */
final class AdminReadAccessTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const array URIS = [
        'me' => '/api/admin/me',
        'capabilities' => '/api/admin/capabilities',
        'translations' => '/api/admin/translations',
        'translation' => '/api/admin/translations/{defaultTranslationId}',
        'node_types' => '/api/admin/node_types',
        'node_type' => '/api/admin/node_types/Page',
        'node_type_field_candidates' => '/api/admin/node_types/Page/fields/node_references/candidates',
        'nodes' => '/api/admin/nodes',
        // The chroot node of the chrooted personas, readable by every node editor.
        'node' => '/api/admin/nodes/{chrootNodeId}',
        'node_capabilities' => '/api/admin/capabilities?node={chrootNodeId}',
    ];

    /** Operations needing ROLE_ACCESS_NODES: 403, or 404 when an item is not readable. */
    private const array NODE_EDITOR_OPERATIONS = [
        'node_types' => 403,
        'node_type' => 403,
        'node_type_field_candidates' => 403,
        'nodes' => 403,
        'node' => 404,
        'node_capabilities' => 404,
    ];

    /**
     * @return iterable<string, array{Persona|CredentialPersona|null, string, int}>
     */
    public static function matrixProvider(): iterable
    {
        $personas = [
            Persona::BACKEND_MINIMAL->value => [Persona::BACKEND_MINIMAL, false],
            Persona::USER_MANAGER->value => [Persona::USER_MANAGER, false],
            Persona::EDITOR->value => [Persona::EDITOR, true],
            Persona::EDITOR_CHROOTED->value => [Persona::EDITOR_CHROOTED, true],
            Persona::ADMIN->value => [Persona::ADMIN, true],
            Persona::SUPERADMIN->value => [Persona::SUPERADMIN, true],
            CredentialPersona::TOKEN_READONLY->value => [CredentialPersona::TOKEN_READONLY, true],
        ];
        foreach (array_keys(self::URIS) as $operation) {
            yield 'anonymous '.$operation => [null, $operation, 401];
            yield 'full_jwt '.$operation => [CredentialPersona::FULL_JWT, $operation, 401];
            foreach ($personas as $label => [$persona, $nodeEditor]) {
                $denied = !$nodeEditor && isset(self::NODE_EDITOR_OPERATIONS[$operation]);
                yield $label.' '.$operation => [$persona, $operation, $denied ? self::NODE_EDITOR_OPERATIONS[$operation] : 200];
            }
        }
    }

    /**
     * @dataProvider matrixProvider
     */
    public function testMatrix(Persona|CredentialPersona|null $persona, string $operation, int $status): void
    {
        $options = match (true) {
            $persona instanceof Persona => ['auth_bearer' => self::personaApiToken($persona)['secret']],
            $persona instanceof CredentialPersona => ['auth_bearer' => self::credential($persona)],
            default => [],
        };
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $uri = strtr(self::URIS[$operation], [
            '{defaultTranslationId}' => (string) $connection->fetchOne('SELECT id FROM translations WHERE default_translation = 1'),
            '{chrootNodeId}' => (string) $connection->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]),
        ]);

        self::createClient()->request('GET', $uri, $options);

        if (200 === $status) {
            self::assertResponseIsSuccessful();
        } else {
            self::assertProblemJson($status);
        }
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }
}
