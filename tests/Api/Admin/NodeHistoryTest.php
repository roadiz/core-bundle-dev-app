<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Gedmo\Loggable\LoggableListener;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/nodes/{id}/logs` (NodeVoter::READ, else 404, then NodeVoter::READ_LOGS, else
 * 403; IP, raw data and so user email only with ROLE_ACCESS_LOGS) and
 * `GET /api/admin/node_sources/{id}/versions[/{version}]` (NodeVoter::READ on its node, else 404,
 * then ROLE_ACCESS_VERSIONS, else 403): history of a node and versions of its node-sources.
 */
final class NodeHistoryTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $nodes = [];
    /** @var list<int> */
    private array $sources = [];
    /** @var list<int> */
    private array $users = [];
    /** @var list<int> */
    private array $logs = [];

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ([[User::class, $this->users], [Node::class, array_reverse($this->nodes)]] as [$class, $ids]) {
            foreach ($ids as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        }
        $connection = $this->connection();
        $connection->executeStatement(
            'DELETE FROM log WHERE (entity_class = :node AND entity_id IN (:nodes)) OR (entity_class = :source AND entity_id IN (:sources))',
            ['node' => Node::class, 'nodes' => ['0', ...array_map(strval(...), $this->nodes)], 'source' => NodesSources::class, 'sources' => ['0', ...array_map(strval(...), $this->sources)]],
            ['nodes' => ArrayParameterType::STRING, 'sources' => ArrayParameterType::STRING],
        );
        $connection->executeStatement('DELETE FROM log WHERE id IN (:ids)', ['ids' => [0, ...$this->logs]], ['ids' => ArrayParameterType::INTEGER]);
        $connection->executeStatement(
            'DELETE FROM user_log_entries WHERE object_class = :class AND object_id IN (:sources)',
            ['class' => NSPage::class, 'sources' => ['0', ...array_map(strval(...), $this->sources)]],
            ['sources' => ArrayParameterType::STRING],
        );

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        $source = $this->createPage();
        foreach ($this->uris($source) as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    public function testReadOnlyTokenReadsLogs(): void
    {
        self::createClient()->request('GET', $this->uris($this->createPage())['logs'], ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);

        self::assertResponseIsSuccessful();
    }

    /**
     * READ_LOGS needs ROLE_ACCESS_NODES or ROLE_ACCESS_LOGS, and excludes the chroot node itself:
     * a chrooted editor reads the chroot node (READ) but not its logs (403).
     */
    public function testLogsAccess(): void
    {
        $outside = $this->uris($this->createPage())['logs'];
        $chrootId = $this->nodeIdByName(PersonaStory::CHROOT_NODE_NAME);
        $insideChroot = $this->uris($this->createPage($chrootId))['logs'];

        // Subject-less SEARCH vote first (ROLE_ACCESS_NODES).
        $this->request($outside, Persona::BACKEND_MINIMAL);
        self::assertProblemJson(403);
        foreach ([Persona::EDITOR, Persona::ADMIN] as $persona) {
            $this->request($outside, $persona);
            self::assertResponseIsSuccessful();
        }
        $this->request($outside, Persona::EDITOR_CHROOTED);
        self::assertProblemJson(404);
        $this->request($insideChroot, Persona::EDITOR_CHROOTED);
        self::assertResponseIsSuccessful();
        $this->request('/api/admin/nodes/'.$chrootId.'/logs', Persona::EDITOR_CHROOTED);
        self::assertProblemJson(403);

        foreach ([(string) \PHP_INT_MAX, 'abc'] as $id) {
            $this->request('/api/admin/nodes/'.$id.'/logs', Persona::ADMIN);
            self::assertProblemJson(404);
        }
    }

    /**
     * Without ROLE_ACCESS_LOGS, the IP address and the raw additional data (user email…) are
     * null; the username and user id stay, as in the back-office node history.
     */
    public function testLogsHideSensitiveDataWithoutLogsRole(): void
    {
        $source = $this->createPage();
        $nodeId = (int) $source->getNode()->getId();
        $this->insertLog(Node::class, $nodeId, 'Node settings updated', '2026-01-01 10:00:00');
        $this->insertLog(NodesSources::class, (int) $source->getId(), 'Node-source updated', '2026-01-02 10:00:00');

        $logs = $this->get($this->uris($source)['logs'], Persona::EDITOR)['hydra:member'];
        self::assertSame(['Node-source updated', 'Node settings updated'], array_column($logs, 'message'));
        self::assertSame([
            '@id', '@type', 'id', 'loggedAt', 'level', 'levelName', 'message', 'channel', 'username', 'userId', 'entityClass', 'entityId', 'clientIp', 'additionalData',
        ], array_keys($logs[0]));
        self::assertSame('AdminLog', $logs[0]['@type']);
        self::assertSame('history_user', $logs[0]['username']);
        self::assertSame('42', $logs[0]['userId']);
        self::assertSame(200, $logs[0]['level']);
        self::assertSame('INFO', $logs[0]['levelName']);
        self::assertSame('roadiz', $logs[0]['channel']);
        self::assertStringStartsWith('2026-01-02T10:00:00', $logs[0]['loggedAt']);
        self::assertSame([NodesSources::class, (string) $source->getId()], [$logs[0]['entityClass'], $logs[0]['entityId']]);
        self::assertSame([Node::class, (string) $nodeId], [$logs[1]['entityClass'], $logs[1]['entityId']]);
        // A client maps a node-source log to its locale through the node item sources.
        $sources = array_column($this->get('/api/admin/nodes/'.$nodeId, Persona::EDITOR)['sources'], 'locale', 'id');
        self::assertSame('en', $sources[(int) $logs[0]['entityId']] ?? null);
        foreach ($logs as $log) {
            self::assertNull($log['clientIp']);
            self::assertNull($log['additionalData']);
        }
        self::assertStringNotContainsString('history@example.org', (string) self::getClient()->getResponse()->getContent());

        $logs = $this->get($this->uris($source)['logs'], Persona::ADMIN)['hydra:member'];
        self::assertSame('10.0.0.1', $logs[0]['clientIp']);
        self::assertSame('history@example.org', $logs[0]['additionalData']['user_email']);
    }

    /**
     * Newest first, the id as tiebreaker for entries logged at the same time.
     */
    public function testLogsArePaginatedNewestFirst(): void
    {
        $source = $this->createPage();
        $nodeId = (int) $source->getNode()->getId();
        $old = $this->insertLog(Node::class, $nodeId, 'Old', '2025-01-01 10:00:00');
        $first = $this->insertLog(Node::class, $nodeId, 'Same time 1', '2026-01-01 10:00:00');
        $second = $this->insertLog(NodesSources::class, (int) $source->getId(), 'Same time 2', '2026-01-01 10:00:00');
        // A log of another node is not listed.
        $this->insertLog(Node::class, $this->nodeIdByName(PersonaStory::CHROOT_NODE_NAME), 'Other node', '2026-01-01 11:00:00');
        $total = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM log WHERE (entity_class = ? AND entity_id = ?) OR (entity_class = ? AND entity_id = ?)',
            [Node::class, (string) $nodeId, NodesSources::class, (string) $source->getId()],
        );

        $uri = $this->uris($source)['logs'];
        $page = $this->get($uri.'?itemsPerPage=2', Persona::EDITOR);
        self::assertSame($total, $page['hydra:totalItems']);
        self::assertSame([$second, $first], array_column($page['hydra:member'], 'id'));
        self::assertSame($uri.'?itemsPerPage=2&page=2', $page['hydra:view']['hydra:next']);

        $all = array_column($this->get($uri.'?itemsPerPage=100', Persona::EDITOR)['hydra:member'], 'id');
        self::assertSame($old, end($all));
        self::assertNotContains('Other node', array_column($this->get($uri.'?itemsPerPage=100', Persona::EDITOR)['hydra:member'], 'message'));
    }

    /**
     * The log handler stores the class of the logged object, a Doctrine proxy class name for a
     * proxy: matched and exposed as the entity class. A log of another entity with the same id is
     * not listed.
     */
    public function testLogsMatchProxyClassNamesOnly(): void
    {
        $source = $this->createPage();
        $nodeId = (int) $source->getNode()->getId();
        $proxy = $this->insertLog('Proxies\\__CG__\\'.Node::class, $nodeId, 'Logged on a proxy', '2026-01-01 10:00:00');
        $this->insertLog(User::class, $nodeId, 'Other entity, same id', '2026-01-01 11:00:00');
        $this->insertLog(NodesSources::class, $nodeId + 1000000, 'Other node-source', '2026-01-01 11:00:00');

        $logs = $this->get($this->uris($source)['logs'].'?itemsPerPage=100', Persona::EDITOR)['hydra:member'];
        self::assertSame(['Logged on a proxy'], array_column($logs, 'message'));
        self::assertSame([$proxy, Node::class, (string) $nodeId], [$logs[0]['id'], $logs[0]['entityClass'], $logs[0]['entityId']]);
    }

    /**
     * NodeVoter::READ on the node first (404), then ROLE_ACCESS_VERSIONS (403): a refusal never
     * reveals a node-source the user may not read.
     */
    public function testVersionsAccess(): void
    {
        $source = $this->createPage();
        $uris = $this->uris($source);
        $chrootedVersionsReader = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_VERSIONS'], $this->nodeIdByName(PersonaStory::CHROOT_NODE_NAME));
        $insideChroot = $this->uris($this->createPage($this->nodeIdByName(PersonaStory::CHROOT_NODE_NAME)));

        foreach (['versions', 'version'] as $operation) {
            // Readable node, no ROLE_ACCESS_VERSIONS.
            $this->request($uris[$operation], Persona::EDITOR);
            self::assertProblemJson(403);
            $this->request($insideChroot[$operation], Persona::EDITOR_CHROOTED);
            self::assertProblemJson(403);
            // Unreadable node: outside the chroot, or without ROLE_ACCESS_NODES.
            foreach ([Persona::EDITOR_CHROOTED, Persona::BACKEND_MINIMAL] as $persona) {
                $this->request($uris[$operation], $persona);
                self::assertProblemJson(404);
            }
            $this->request($uris[$operation], Persona::ADMIN);
            self::assertResponseIsSuccessful();
            self::createClient()->request('GET', $uris[$operation], ['auth_bearer' => $chrootedVersionsReader]);
            self::assertProblemJson(404);
            self::createClient()->request('GET', $insideChroot[$operation], ['auth_bearer' => $chrootedVersionsReader]);
            self::assertResponseIsSuccessful();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownVersionProvider(): iterable
    {
        yield 'unknown node-source' => ['/api/admin/node_sources/'.\PHP_INT_MAX.'/versions'];
        yield 'node-source id not an integer' => ['/api/admin/node_sources/abc/versions'];
        yield 'unknown node-source, item' => ['/api/admin/node_sources/'.\PHP_INT_MAX.'/versions/1'];
        yield 'unknown version' => ['/api/admin/node_sources/{id}/versions/99'];
        yield 'version zero' => ['/api/admin/node_sources/{id}/versions/0'];
        yield 'version not an integer' => ['/api/admin/node_sources/{id}/versions/abc'];
    }

    /**
     * @dataProvider unknownVersionProvider
     */
    public function testUnknownVersionIs404(string $uri): void
    {
        $this->request(str_replace('{id}', (string) $this->createPage()->getId(), $uri), Persona::ADMIN);

        self::assertProblemJson(404);
    }

    /**
     * Version number, action, date and username, newest first; no field value in the list.
     */
    public function testVersionsAreListedNewestFirst(): void
    {
        $source = $this->createVersionedPage();
        $uri = $this->uris($source)['versions'];

        $page = $this->get($uri.'?itemsPerPage=2', Persona::ADMIN);
        self::assertSame(3, $page['hydra:totalItems']);
        self::assertSame([3, 2], array_column($page['hydra:member'], 'version'));
        self::assertSame($uri.'?itemsPerPage=2&page=2', $page['hydra:view']['hydra:next']);
        $member = $page['hydra:member'][0];
        self::assertSame(['@id', '@type', 'version', 'action', 'loggedAt', 'username', 'data'], array_keys($member));
        self::assertSame($uri.'/3', $member['@id']);
        self::assertSame('AdminVersion', $member['@type']);
        self::assertSame('update', $member['action']);
        self::assertSame('history_editor', $member['username']);
        self::assertNull($member['data']);

        self::assertSame('create', $this->get($uri.'?itemsPerPage=2&page=2', Persona::ADMIN)['hydra:member'][0]['action']);
    }

    /**
     * A version holds the values recorded up to it (Gedmo stores changed values only), serialized
     * as the current node fields; relations are not versioned, so not returned.
     */
    public function testVersionHoldsFieldValues(): void
    {
        $source = $this->createVersionedPage();
        $uri = $this->uris($source)['versions'];

        $first = $this->get($uri.'/1', Persona::ADMIN);
        self::assertSame($uri.'/1', $first['@id']);
        self::assertSame(1, $first['version']);
        self::assertSame('create', $first['action']);
        self::assertSame(['title', 'publishedAt', 'unpublishedAt', 'fields'], array_keys($first['data']));
        self::assertSame('History v1', $first['data']['title']);
        self::assertNotNull($first['data']['publishedAt']);
        // Stored as JSON, dates are read back as dates.
        self::assertSame('2030-01-02T10:00:00+00:00', $first['data']['unpublishedAt']);
        self::assertSame('First subtitle', $first['data']['fields']['sub_title']);
        self::assertSame('First content', $first['data']['fields']['content']);
        self::assertFalse($first['data']['fields']['sticky']);
        self::assertArrayNotHasKey('node_references', $first['data']['fields']);
        self::assertArrayNotHasKey('images', $first['data']['fields']);

        $second = $this->get($uri.'/2', Persona::ADMIN);
        self::assertSame('History v2', $second['data']['title']);
        self::assertSame('First subtitle', $second['data']['fields']['sub_title']);

        $third = $this->get($uri.'/3', Persona::ADMIN);
        self::assertSame('History v2', $third['data']['title']);
        self::assertSame('Third subtitle', $third['data']['fields']['sub_title']);
        self::assertSame('First content', $third['data']['fields']['content']);

        // Replayed without touching the node-source.
        self::assertSame('History v2', $this->connection()->fetchOne('SELECT title FROM nodes_sources WHERE id = ?', [$source->getId()]));
    }

    /**
     * Version values are filtered by NodeTypeFieldVoter::VIEW, as the current node fields.
     */
    public function testVersionFieldsAreFilteredByViewVote(): void
    {
        $uri = $this->uris($this->createVersionedPage())['versions'].'/3';

        $client = self::createClient();
        $this->denyViewOn('sub_title');
        $secret = self::personaApiToken(Persona::ADMIN)['secret'];
        $fields = $client->request('GET', $uri, ['auth_bearer' => $secret])->toArray()['data']['fields'];

        self::assertArrayNotHasKey('sub_title', $fields);
        self::assertSame('First content', $fields['content']);
    }

    /**
     * Stands for a project voter refusing NodeTypeFieldVoter::VIEW on a field: the core voter only
     * refuses relation fields, which are not versioned. Installed before the checker is used.
     */
    private function denyViewOn(string $fieldName): void
    {
        $container = static::getContainer();
        $inner = new AuthorizationChecker($container->get('security.token_storage'), $container->get('security.access.decision_manager'));
        $container->set('security.authorization_checker', new readonly class($inner, $fieldName) implements AuthorizationCheckerInterface {
            public function __construct(private AuthorizationCheckerInterface $inner, private string $fieldName)
            {
            }

            #[\Override]
            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                if (NodeTypeFieldVoter::VIEW === $attribute && $subject instanceof NodeTypeField && $subject->getName() === $this->fieldName) {
                    return false;
                }

                return $this->inner->isGranted($attribute, $subject, $accessDecision);
            }
        });
    }

    /**
     * Three versions of the English node-source: created ("History v1", subtitle and content),
     * title changed, subtitle changed.
     */
    private function createVersionedPage(): NSPage
    {
        static::getContainer()->get(LoggableListener::class)->setUsername('history_editor');
        $source = $this->createPage(null, function (NSPage $source): void {
            $source->setTitle('History v1');
            $source->setUnpublishedAt(new \DateTime('2030-01-02T10:00:00+00:00'));
            $source->setSubTitle('First subtitle');
            $source->setContent('First content');
        });
        $source->setTitle('History v2');
        $this->em()->flush();
        $source->setSubTitle('Third subtitle');
        $this->em()->flush();

        return $source;
    }

    /**
     * @param (callable(NSPage): void)|null $configure
     */
    private function createPage(?int $parentId = null, ?callable $configure = null): NSPage
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);
        $parent = null !== $parentId ? $this->em()->find(Node::class, $parentId) : null;

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation, parent: $parent, flush: false);
        self::assertInstanceOf(NSPage::class, $source);
        if (null !== $configure) {
            $configure($source);
        }
        $this->em()->flush();
        if (null !== $parent) {
            // The back-office purges it on node creation events, not dispatched here.
            $container->get(CachedNodeOffspringResolverInterface::class)->purgeOffspringCache($parent);
        }
        $this->nodes[] = (int) $source->getNode()->getId();
        $this->sources[] = (int) $source->getId();

        return $source;
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles, int $chrootId): string
    {
        $user = new User();
        $user->setUsername('history-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot($this->em()->find(Node::class, $chrootId));
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'history test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function insertLog(string $entityClass, int $entityId, string $message, string $datetime): int
    {
        $this->connection()->insert('log', [
            'user_id' => '42',
            'username' => 'history_user',
            'datetime' => $datetime,
            'client_ip' => '10.0.0.1',
            'channel' => 'roadiz',
            'entity_class' => $entityClass,
            'entity_id' => (string) $entityId,
            'additional_data' => json_encode(['user_email' => 'history@example.org', 'user_id' => 42], \JSON_THROW_ON_ERROR),
            'level' => 200,
            'message' => $message,
        ]);

        $id = (int) $this->connection()->lastInsertId();
        $this->logs[] = $id;

        return $id;
    }

    /**
     * @return array{logs: string, versions: string, version: string}
     */
    private function uris(NodesSources $source): array
    {
        $versions = '/api/admin/node_sources/'.$source->getId().'/versions';

        return [
            'logs' => '/api/admin/nodes/'.$source->getNode()->getId().'/logs',
            'versions' => $versions,
            'version' => $versions.'/1',
        ];
    }

    private function request(string $uri, Persona $persona): void
    {
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    private function nodeIdByName(string $nodeName): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [$nodeName]);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
