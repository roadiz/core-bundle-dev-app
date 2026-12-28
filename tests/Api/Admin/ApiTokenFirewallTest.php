<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use Zenstruck\Foundry\Test\Factories;

/**
 * `api_admin` firewall: personal tokens only, stateless, User entity reloaded and checked,
 * access_control on ROLE_BACKEND_USER. Probed on `GET /api/admin/me/tokens`.
 */
final class ApiTokenFirewallTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    private const string URI = '/api/admin/me/tokens';

    protected static ?bool $alwaysBootKernel = true;

    /**
     * @return iterable<string, array{CredentialPersona}>
     */
    public static function refusedCredentialProvider(): iterable
    {
        foreach ([
            CredentialPersona::TOKEN_REVOKED,
            CredentialPersona::TOKEN_EXPIRED,
            CredentialPersona::PREVIEW_JWT,
            CredentialPersona::LOGIN_LINK_JWT,
            CredentialPersona::FULL_JWT,
        ] as $credential) {
            yield $credential->value => [$credential];
        }
    }

    /**
     * @dataProvider refusedCredentialProvider
     */
    public function testRefusedCredentialGets401(CredentialPersona $credential): void
    {
        $client = self::createClient();
        $client->request('GET', self::URI, ['auth_bearer' => self::credential($credential)]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testJwtStillWorksOnPublicApi(): void
    {
        self::createClient()->request('GET', '/api/me', ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{Persona}>
     */
    public static function personaProvider(): iterable
    {
        foreach ([Persona::BACKEND_MINIMAL, Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN, Persona::SUPERADMIN] as $persona) {
            yield $persona->value => [$persona];
        }
    }

    /**
     * @dataProvider personaProvider
     */
    public function testPersonaTokenListsOwnActiveTokensOnly(Persona $persona): void
    {
        $other = self::personaApiToken(Persona::USER_MANAGER);
        $revoked = self::personaApiToken($persona);
        $revoked['token']->revoke();
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        ['token' => $token, 'secret' => $secret] = self::personaApiToken($persona);

        $response = self::createClient()->request('GET', self::URI, ['auth_bearer' => $secret]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        $members = $response->toArray()['hydra:member'] ?? null;
        self::assertIsArray($members);
        $ids = array_column($members, 'id');
        self::assertContains($token->getId(), $ids);
        self::assertNotContains($revoked['token']->getId(), $ids);
        self::assertNotContains($other['token']->getId(), $ids);

        $current = array_values(array_filter($members, fn (array $member) => $member['id'] === $token->getId()))[0];
        self::assertTrue($current['current']);
        self::assertSame('/api/admin/me/tokens/'.$token->getId(), $current['@id']);
        // Admin output is stable: null values are serialized (lastUsedAt).
        self::assertSame(['@id', '@type', 'id', 'name', 'readOnly', 'administration', 'createdFrom', 'createdAt', 'expiresAt', 'sessionExpiresAt', 'lastUsedAt', 'current'], array_keys($current));
        self::assertStringNotContainsString($secret, (string) $response->getContent());
        self::assertStringNotContainsString($token->getSecretHash(), (string) $response->getContent());
    }

    public function testReadOnlyTokenCanRead(): void
    {
        self::createClient()->request('GET', self::URI, ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);

        self::assertResponseIsSuccessful();
    }

    public function testAnonymousGets401(): void
    {
        self::createClient()->request('GET', self::URI);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }

    public function testRozierSessionDoesNotAuthenticate(): void
    {
        $client = self::createClient();
        self::loginPersona($client, Persona::SUPERADMIN);
        $client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();

        $client->request('GET', self::URI);

        self::assertResponseStatusCodeSame(401);
    }

    public function testFirewallIsStateless(): void
    {
        $client = self::createClient();
        $client->request('GET', self::URI, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasCookie('PHPSESSID');

        // Same client, cookies of the previous request only.
        $client->request('GET', self::URI);

        self::assertResponseStatusCodeSame(401);
    }

    public function testDisabledUserGets401(): void
    {
        [$user, $secret] = $this->createBackendUserWithToken('disabled');
        $user->setEnabled(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::createClient()->request('GET', self::URI, ['auth_bearer' => $secret]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testUserWithoutBackendRoleGets403(): void
    {
        [$user, $secret] = $this->createBackendUserWithToken('demoted');
        $user->setUserRoles(['ROLE_USER']);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::createClient()->request('GET', self::URI, ['auth_bearer' => $secret]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testRepeatedRequestsWriteLastUsedAtOnceAndNoUserData(): void
    {
        ['token' => $token, 'secret' => $secret] = self::personaApiToken(Persona::EDITOR);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $userRow = fn () => $connection->fetchAssociative('SELECT * FROM users WHERE username = ?', [Persona::EDITOR->username()]);
        $lastUsedAt = fn () => $connection->fetchOne('SELECT last_used_at FROM api_tokens WHERE id = ?', [$token->getId()]);
        $before = $userRow();
        self::assertNull($lastUsedAt());

        $client = self::createClient();
        $client->request('GET', self::URI, ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        $firstUse = $lastUsedAt();
        self::assertNotNull($firstUse);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', self::URI, ['auth_bearer' => $secret]);
            self::assertResponseIsSuccessful();
        }

        self::assertSame($firstUse, $lastUsedAt());
        self::assertSame($before, $userRow());

        // Written again once the interval has elapsed.
        $connection->update('api_tokens', ['last_used_at' => '2000-01-01 00:00:00'], ['id' => $token->getId()]);
        $client->request('GET', self::URI, ['auth_bearer' => $secret]);
        self::assertNotSame('2000-01-01 00:00:00', $lastUsedAt());
    }

    /**
     * @return array{User, string}
     */
    private function createBackendUserWithToken(string $suffix): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('api_token_'.$suffix.'_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword(bin2hex(random_bytes(16)));
        $em->persist($user);
        $em->flush();

        $issued = self::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'test', ApiTokenOrigin::CONSOLE);

        return [$user, $issued['secret']];
    }
}
