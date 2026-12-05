<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Monolog\Logger;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office history pages grant and deny access from the roles they required before LogVoter:
 * the global history needs ROLE_ACCESS_LOGS, a user history UserVoter::VIEW_HISTORY (own history,
 * or ROLE_ACCESS_LOGS and ROLE_ACCESS_USERS), a node history NodeVoter::READ_LOGS (ROLE_ACCESS_NODES
 * or ROLE_ACCESS_LOGS, inside the user chroot but not on it). These lists are not filtered entry by
 * entry: the global history and the dashboard show the logs of nodes outside the user chroot.
 */
final class LogAccessTest extends WebTestCase
{
    private const array ROLE_SETS = [
        'backend user only' => [],
        'nodes' => ['ROLE_ACCESS_NODES'],
        'logs' => ['ROLE_ACCESS_LOGS'],
        'users' => ['ROLE_ACCESS_USERS'],
        'logs + users' => ['ROLE_ACCESS_LOGS', 'ROLE_ACCESS_USERS'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Reverse order: logs and users (they reference their chroot), then child nodes before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testGlobalHistoryIsGrantedFromLogsRole(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', '/rz-admin/history');

            self::assertResponseStatusCodeSame($this->has($roles, 'ROLE_ACCESS_LOGS') ? 200 : 403, $label);
        }
    }

    public function testUserHistoryIsGrantedFromLogsAndUsersRolesOrOwnAccount(): void
    {
        $target = $this->createUser([]);
        $superadmin = $this->createUser(['ROLE_SUPERADMIN']);

        foreach (self::ROLE_SETS as $label => $roles) {
            $actor = $this->createUser($roles);
            $this->client->loginUser($actor, 'main');
            $both = $this->has($roles, 'ROLE_ACCESS_LOGS') && $this->has($roles, 'ROLE_ACCESS_USERS');

            $this->client->request('GET', '/rz-admin/history/user/'.$target->getId());
            self::assertResponseStatusCodeSame($both ? 200 : 403, $label.' on another user');

            $this->client->request('GET', '/rz-admin/history/user/'.$superadmin->getId());
            self::assertResponseStatusCodeSame(\in_array('ROLE_SUPERADMIN', $roles, true) ? 200 : 403, $label.' on a superadmin');

            $this->client->request('GET', '/rz-admin/history/user/'.$actor->getId());
            self::assertResponseStatusCodeSame(200, $label.' on its own account');
        }
    }

    public function testNodeHistoryIsGrantedFromNodesOrLogsRole(): void
    {
        $node = $this->createNode('node');

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', '/rz-admin/nodes/history/'.$node->getId());

            self::assertResponseStatusCodeSame(
                $this->has($roles, 'ROLE_ACCESS_NODES') || $this->has($roles, 'ROLE_ACCESS_LOGS') ? 200 : 403,
                $label
            );
        }
    }

    public function testChrootedUserReadsNodeHistoryInsideChrootOnly(): void
    {
        $chroot = $this->createNode('chroot');
        $inside = $this->createNode('inside', $chroot);
        $outside = $this->createNode('outside');

        foreach (['nodes' => ['ROLE_ACCESS_NODES'], 'logs' => ['ROLE_ACCESS_LOGS']] as $label => $roles) {
            $this->client->loginUser($this->createUser($roles, $chroot), 'main');

            $this->client->request('GET', '/rz-admin/nodes/history/'.$inside->getId());
            self::assertResponseStatusCodeSame(200, $label.' inside chroot');
            $this->client->request('GET', '/rz-admin/nodes/history/'.$chroot->getId());
            self::assertResponseStatusCodeSame(403, $label.' on chroot');
            $this->client->request('GET', '/rz-admin/nodes/history/'.$outside->getId());
            self::assertResponseStatusCodeSame(403, $label.' outside chroot');
        }
    }

    /**
     * The global history and the dashboard are not filtered by node: a chrooted user with
     * ROLE_ACCESS_LOGS sees the log of a node outside its chroot, any back-office user the
     * latest node logs on the dashboard.
     */
    public function testHistoryListsAreNotFilteredByNode(): void
    {
        $chroot = $this->createNode('chroot');
        $outside = $this->createNode('outside');
        $log = $this->createNodeLog($outside);

        $this->client->loginUser($this->createUser(['ROLE_ACCESS_LOGS'], $chroot), 'main');
        $this->client->request('GET', '/rz-admin/history');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($log->getMessage(), (string) $this->client->getResponse()->getContent());

        $this->client->loginUser($this->createUser([]), 'main');
        $crawler = $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#latest-sources [alt="'.$this->token.' entry"]'));
    }

    private function createNodeLog(Node $node): Log
    {
        $log = new Log(Logger::INFO, $this->token.' log of '.$node->getNodeName());
        $log->setEntityClass(Node::class);
        $log->setEntityId($node->getId());
        $log->setAdditionalData([
            'node_id' => $node->getId(),
            'entity_title' => $this->token.' entry',
            'user_picture_url' => 'https://example.test/picture.png',
            'user_public_name' => $this->token.' entry',
        ]);
        $this->em()->persist($log);
        $this->em()->flush();
        $this->created[] = [Log::class, (int) $log->getId()];

        return $log;
    }

    /**
     * @param list<string> $roles
     */
    private function has(array $roles, string $role): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || \in_array($role, $roles, true);
    }

    private function createNode(string $suffix, ?Node $parent = null): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setNodeName('log-access-'.$this->token.'-'.$suffix);
        $source->setTitle($this->token.' '.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source->getNode();
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $this->em()->clear();
        $user = new User();
        $user->setUsername('log-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        if (null !== $chroot) {
            $user->setChroot($this->em()->find(Node::class, $chroot->getId()));
        }
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
