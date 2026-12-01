<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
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
    ];

    /** Operations needing ROLE_ACCESS_NODES. */
    private const array NODE_EDITOR_OPERATIONS = ['node_types', 'node_type'];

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
                $denied = !$nodeEditor && \in_array($operation, self::NODE_EDITOR_OPERATIONS, true);
                yield $label.' '.$operation => [$persona, $operation, $denied ? 403 : 200];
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
        $defaultTranslationId = self::getContainer()->get('doctrine')->getConnection()
            ->fetchOne('SELECT id FROM translations WHERE default_translation = 1');

        self::createClient()->request('GET', str_replace('{defaultTranslationId}', (string) $defaultTranslationId, self::URIS[$operation]), $options);

        if (200 === $status) {
            self::assertResponseIsSuccessful();
        } else {
            self::assertProblemJson($status);
        }
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }
}
