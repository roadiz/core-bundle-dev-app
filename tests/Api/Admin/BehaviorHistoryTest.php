<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\AdminBehaviorKernel;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use Zenstruck\Foundry\Test\Factories;

/**
 * History of a third-party entity declaring the `logs`, `versions` and `usage` behaviours (AdminBehaviorKernel):
 * entries written through the logger with `['entity' => $thing]` (Doctrine log handler on the `app` channel) and
 * versions recorded by Gedmo Loggable with Roadiz's UserLogEntry, without any other code.
 */
final class BehaviorHistoryTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminBehaviorKernel::class;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $em = $this->em();
        $schemaTool = new SchemaTool($em);
        $metadata = [$em->getClassMetadata(BehaviorThing::class)];
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        // Ids restart with the table: forget the history of previous things.
        $em->getConnection()->executeStatement('DELETE FROM log WHERE entity_class = ?', [BehaviorThing::class]);
        $em->getConnection()->executeStatement('DELETE FROM user_log_entries WHERE object_class = ?', [BehaviorThing::class]);
    }

    public function testLogsVersionsAndUsage(): void
    {
        $em = $this->em();
        $thing = new BehaviorThing();
        $thing->title = 'First';
        $em->persist($thing);
        $em->flush();
        $thing->title = 'Second';
        $em->flush();
        $logger = static::getContainer()->get(LoggerInterface::class);
        \assert($logger instanceof LoggerInterface);
        $logger->info('Thing renamed', ['entity' => $thing]);
        $uri = '/api/admin/test_behavior_things/'.$thing->id;
        $superadmin = self::personaApiToken(Persona::SUPERADMIN)['secret'];
        $client = self::createClient();

        $logs = $client->request('GET', $uri.'/logs', ['auth_bearer' => $superadmin])->toArray();
        self::assertSame(['Thing renamed'], array_column($logs['hydra:member'] ?? $logs['member'], 'message'));

        $versions = $client->request('GET', $uri.'/versions', ['auth_bearer' => $superadmin])->toArray();
        $members = $versions['hydra:member'] ?? $versions['member'];
        self::assertSame([2, 1], array_column($members, 'version'));
        self::assertSame([$uri.'/versions/2', $uri.'/versions/1'], array_column($members, '@id'));
        $version = $client->request('GET', $uri.'/versions/1', ['auth_bearer' => $superadmin])->toArray();
        self::assertSame(['title' => 'First'], $version['data']);
        self::assertSame('create', $version['action']);

        $usage = $client->request('GET', $uri.'/usage', ['auth_bearer' => $superadmin])->toArray();
        self::assertSame([], $usage['groups']);
        $counts = $client->request('GET', '/api/admin/test_behavior_things/usage_counts?id[]='.$thing->id, ['auth_bearer' => $superadmin])->toArray();
        self::assertSame([(string) $thing->id => ['groups' => [], 'total' => 0]], $counts['items']);

        // Logs and versions need their right after the subject vote (READ: every back-office user).
        $reader = self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'];
        $client->request('GET', $uri.'/logs', ['auth_bearer' => $reader]);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $uri.'/versions', ['auth_bearer' => $reader]);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/admin/test_behavior_things/'.($thing->id + 1000).'/logs', ['auth_bearer' => $superadmin]);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * A third-party reverter (BehaviorThingVersionReverter) gets `POST …/versions/{version}/revert`, voted EDIT on the
     * subject by default.
     */
    public function testRevert(): void
    {
        $em = $this->em();
        $thing = new BehaviorThing();
        $thing->title = 'First';
        $em->persist($thing);
        $em->flush();
        $thing->title = 'Second';
        $em->flush();
        $uri = '/api/admin/test_behavior_things/'.$thing->id.'/versions/1/revert';
        $client = self::createClient();
        $options = ['auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret'], 'headers' => ['Accept' => 'application/json']];

        $planned = $client->request('POST', $uri.'?dryRun=1', $options)->toArray();
        self::assertSame(['changes' => ['title' => ['from' => 'Second', 'to' => 'First']], 'warnings' => []], $planned);
        self::assertSame($planned, $client->request('POST', $uri, $options)->toArray());
        $em->clear();
        self::assertSame('First', $em->find(BehaviorThing::class, $thing->id)?->title);

        // Without ROLE_ACCESS_VERSIONS.
        $client->request('POST', $uri, ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertResponseStatusCodeSame(403);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
