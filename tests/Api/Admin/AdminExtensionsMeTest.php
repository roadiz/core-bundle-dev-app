<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\Connection;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use RZ\Roadiz\ApiBundle\Tests\Admin\Extension\AdminExtensionKernel;
use Zenstruck\Foundry\Test\Factories;

/**
 * `extensions` of `GET /api/admin/me` and `GET /api/admin/capabilities` with a test admin
 * extension (AdminExtensionKernel): its name and version, and its creatable entities filtered by
 * the actor's roles, empty for a read-only token and under a node.
 */
final class AdminExtensionsMeTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminExtensionKernel::class;
    }

    /**
     * @return iterable<string, array{Persona, bool, list<string>}>
     */
    public static function personaProvider(): iterable
    {
        yield 'backend_minimal' => [Persona::BACKEND_MINIMAL, false, []];
        yield 'user_manager' => [Persona::USER_MANAGER, false, []];
        yield 'editor' => [Persona::EDITOR, false, ['events', 'places']];
        yield 'editor read-only' => [Persona::EDITOR, true, []];
        yield 'superadmin' => [Persona::SUPERADMIN, false, ['events', 'places']];
        yield 'superadmin read-only' => [Persona::SUPERADMIN, true, []];
    }

    /**
     * @dataProvider personaProvider
     *
     * @param list<string> $creatable
     */
    public function testExtensionsAreListedWithTheirCreatableEntities(Persona $persona, bool $readOnly, array $creatable): void
    {
        $secret = self::personaApiToken($persona, $readOnly)['secret'];
        $client = self::createClient();
        $expected = [['name' => 'test_events', 'version' => '1.2.0', 'creatable' => $creatable]];

        foreach (['/api/admin/me', '/api/admin/capabilities'] as $path) {
            $response = $client->request('GET', $path, ['auth_bearer' => $secret])->toArray();
            self::assertResponseIsSuccessful();
            self::assertSame(RoadizApiBundle::API_VERSION, $response['apiVersion']);
            self::assertSame($expected, $response['extensions'], $path);
        }
    }

    public function testNoCreatableEntityUnderANode(): void
    {
        $nodeId = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);

        $response = self::createClient()->request('GET', '/api/admin/capabilities?node='.$nodeId, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ])->toArray();

        self::assertResponseIsSuccessful();
        self::assertSame([['name' => 'test_events', 'version' => '1.2.0', 'creatable' => []]], $response['extensions']);
    }
}
