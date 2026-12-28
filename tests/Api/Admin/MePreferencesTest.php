<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET|PUT /api/admin/me/preferences`: one opaque JSON object per user, bounded in size,
 * refused to read-only tokens in writing, deleted with its user.
 */
final class MePreferencesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string URI = '/api/admin/me/preferences';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::connection()->executeStatement('DELETE FROM api_user_preferences');
    }

    public function testEmptyByDefault(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR, true)['secret'];

        $response = self::createClient()->request('GET', self::URI, ['auth_bearer' => $secret, 'headers' => ['Accept' => 'application/json']]);

        self::assertResponseIsSuccessful();
        // An empty JSON object, not an empty list.
        self::assertSame('{"preferences":{},"updatedAt":null}', $response->getContent());
    }

    public function testPutReplacesThePreferences(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client = self::createClient();
        $options = ['auth_bearer' => $secret, 'headers' => ['Accept' => 'application/json']];

        $client->request('PUT', self::URI, [...$options, 'json' => ['preferences' => ['theme' => 'dark', 'display' => ['nodes' => 'grid']]]]);
        self::assertResponseIsSuccessful();
        $response = $client->request('PUT', self::URI, [...$options, 'json' => ['preferences' => ['display' => ['documents' => 'list']]]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['display' => ['documents' => 'list']], $response->toArray()['preferences']);

        $body = $client->request('GET', self::URI, $options)->toArray();
        self::assertSame(['display' => ['documents' => 'list']], $body['preferences']);
        self::assertIsString($body['updatedAt']);

        $client->request('PUT', self::URI, [...$options, 'json' => ['preferences' => new \stdClass()]]);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('{"preferences":{},', $client->request('GET', self::URI, $options)->getContent());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidProvider(): iterable
    {
        // Default roadiz_api.admin.preferences_max_size: 65536 bytes.
        yield 'too large' => [['blob' => str_repeat('a', 65536)]];
        yield 'list' => [['dark', 'grid']];
    }

    /**
     * @dataProvider invalidProvider
     */
    public function testInvalidDocumentIsRefused(mixed $preferences): void
    {
        $user = self::persona(Persona::EDITOR);
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];

        self::createClient()->request('PUT', self::URI, ['auth_bearer' => $secret, 'json' => ['preferences' => $preferences]]);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse(self::connection()->fetchOne('SELECT 1 FROM api_user_preferences WHERE user_id = ?', [$user->getId()]));
    }

    public function testReadOnlyTokenCannotWrite(): void
    {
        $user = self::persona(Persona::EDITOR);
        $secret = self::personaApiToken(Persona::EDITOR, true)['secret'];

        self::createClient()->request('PUT', self::URI, ['auth_bearer' => $secret, 'json' => ['preferences' => ['theme' => 'dark']]]);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse(self::connection()->fetchOne('SELECT 1 FROM api_user_preferences WHERE user_id = ?', [$user->getId()]));
    }

    public function testPreferencesAreIsolatedBetweenUsers(): void
    {
        $client = self::createClient();
        $editor = ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'], 'headers' => ['Accept' => 'application/json']];
        $publisher = ['auth_bearer' => self::personaApiToken(Persona::PUBLISHER)['secret'], 'headers' => ['Accept' => 'application/json']];

        $client->request('PUT', self::URI, [...$editor, 'json' => ['preferences' => ['theme' => 'dark']]]);
        self::assertResponseIsSuccessful();
        $client->request('PUT', self::URI, [...$publisher, 'json' => ['preferences' => ['theme' => 'light']]]);
        self::assertResponseIsSuccessful();

        self::assertSame(['theme' => 'dark'], $client->request('GET', self::URI, $editor)->toArray()['preferences']);
        self::assertSame(['theme' => 'light'], $client->request('GET', self::URI, $publisher)->toArray()['preferences']);
    }

    public function testPreferencesAreDeletedWithTheUser(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $user = new User();
        $user->setUsername('preferences_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();
        $userId = $user->getId();
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        self::assertInstanceOf(ApiTokenIssuer::class, $issuer);
        $secret = $issuer->issue($user, 'test', ApiTokenOrigin::CONSOLE)['secret'];

        self::createClient()->request('PUT', self::URI, ['auth_bearer' => $secret, 'json' => ['preferences' => ['theme' => 'dark']]]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_user_preferences WHERE user_id = ?', [$userId]));

        self::connection()->delete('users', ['id' => $userId]);

        self::assertSame(0, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_user_preferences WHERE user_id = ?', [$userId]));
    }

    private static function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
