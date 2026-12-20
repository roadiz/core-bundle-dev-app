<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/nodes/trash/empty` (TrashManager): NodeVoter::EMPTY_TRASH, without subject; deleted roots holding
 * a user chroot stay in the trash.
 */
final class NodeTrashTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $created = [];
    /** @var list<int> */
    private array $users = [];
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->maxLogId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->users as $id) {
            $user = $em->find(User::class, $id);
            if (null !== $user) {
                $em->remove($user);
                $em->flush();
            }
        }
        foreach (array_reverse($this->created) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testDeleterEmptiesTheTrashButKeepsAChroot(): void
    {
        $holder = $this->createDeletedNode();
        $chroot = $this->createDeletedNode($holder);
        $this->createChrootedUser($chroot);
        $removed = $this->createDeletedNode();
        $removedChild = $this->createDeletedNode($removed);
        $alive = $this->createNode();

        $result = $this->post('', Persona::DELETER);
        self::assertResponseStatusCodeSame(200);
        self::assertGreaterThanOrEqual(1, $result['removed']);
        self::assertSame([$holder, $chroot, $alive], $this->existing([$holder, $chroot, $removed, $removedChild, $alive]));
    }

    public function testEditorAndChrootedUsersMayNotEmptyTheTrash(): void
    {
        $node = $this->createDeletedNode();

        $this->post('', Persona::EDITOR);
        self::assertProblemJson(403);
        $this->post('', $this->createChrootedUser($this->createNode(), ['ROLE_ACCESS_NODES_DELETE']));
        self::assertProblemJson(403);
        self::assertSame([$node], $this->existing([$node]));
    }

    public function testDryRunWarnsAboutAChrootAndWritesNothing(): void
    {
        $holder = $this->createDeletedNode();
        $this->createChrootedUser($this->createDeletedNode($holder));
        $node = $this->createDeletedNode();

        $this->post('', Persona::DELETER, readOnly: true);
        self::assertProblemJson(403);

        $result = $this->post('?dryRun=1', Persona::DELETER, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        $count = $result['changes']['nodes/trash/count'] ?? null;
        self::assertIsArray($count);
        self::assertSame(2, $count['to']);
        self::assertGreaterThanOrEqual(3, $count['from']);
        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString((string) $holder, $result['warnings'][0]);
        self::assertSame([$holder, $node], $this->existing([$holder, $node]));
    }

    public function testLimitRemovesAtMostThatManyRoots(): void
    {
        $this->createDeletedNode();
        $this->createDeletedNode();
        $before = $this->deletedRoots();

        $result = $this->post('?limit=1', Persona::DELETER);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['removed' => 1], $result);
        self::assertSame($before - 1, $this->deletedRoots());

        foreach (['0', '-1', 'all'] as $limit) {
            $this->post('?limit='.$limit, Persona::DELETER);
            self::assertProblemJson(400);
        }
        self::assertSame($before - 1, $this->deletedRoots());
    }

    /**
     * @param Persona|string $persona a persona, or a personal token secret
     *
     * @return array<string, mixed>
     */
    private function post(string $query, Persona|string $persona, bool $readOnly = false): array
    {
        $this->em()->clear();

        return self::createClient()->request('POST', '/api/admin/nodes/trash/empty'.$query, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int> the ids still in the database, in the given order
     */
    private function existing(array $ids): array
    {
        $found = array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM nodes WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]));

        return array_values(array_filter($ids, fn (int $id) => \in_array($id, $found, true)));
    }

    private function deletedRoots(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM nodes n LEFT JOIN nodes p ON p.id = n.parent_node_id WHERE n.status = ? AND (p.id IS NULL OR p.status <> ?)',
            [NodeStatus::DELETED->value, NodeStatus::DELETED->value],
        );
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createChrootedUser(int $chroot, array $roles = []): string
    {
        $user = new User();
        $user->setUsername('node-trash-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot($this->em()->find(Node::class, $chroot));
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'node trash test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function createDeletedNode(?int $parent = null): int
    {
        $id = $this->createNode($parent);
        $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [NodeStatus::DELETED->value, $id]);

        return $id;
    }

    private function createNode(?int $parent = null): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($type);
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $translation,
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->created[] = $id;

        return $id;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
