<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office user and group pages, for each actor role set: which pages open (any status below 400)
 * and which are denied (403).
 *
 * User pages are requested on four targets: the actor's own account, a plain back-office user,
 * a user chrooted inside the chrooted actors' chroot, and a user holding a role no actor but the
 * superadmin has. Group pages are requested on a group whose member is the plain user, and on a
 * group with the same roles whose member is the privileged user.
 */
final class UserGroupBackofficeAccessTest extends WebTestCase
{
    private const array USER_PAGES = ['edit', 'details', 'security', 'roles', 'role remove', 'groups', 'group remove', 'delete'];
    private const array GROUP_PAGES = ['edit', 'roles', 'role remove', 'users', 'user remove', 'delete'];

    private KernelBrowser $client;

    /** @var array<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        try {
            $em = $this->em();
            $em->clear();
            // Users first (they reference groups and chroot nodes), then groups, then nodes, children before parents.
            foreach (array_reverse($this->created) as [$class, $id]) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @return iterable<string, array{list<string>, bool, list<string>}>
     */
    public static function actorProvider(): iterable
    {
        $allUserPages = static fn (string $target): array => array_map(static fn (string $page): string => $target.' '.$page, self::USER_PAGES);
        $allGroupPages = static fn (string $group): array => array_map(static fn (string $page): string => $group.' '.$page, self::GROUP_PAGES);

        /*
         * Denied by the anti-elevation rule, granted before it:
         * - security, roles and groups of one's own account (users managers);
         * - details of a user out of the actor's reach (holding a role it lacks, or outside its chroot);
         * - roles, deletion and member removal of a group with a member out of the actor's reach.
         */
        yield 'backend user' => [[], false, ['own edit', 'own details']];
        yield 'users' => [
            ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE'],
            false,
            ['own edit', 'own details', 'own delete', ...$allUserPages('plain'), ...$allUserPages('inner')],
        ];
        yield 'users chrooted' => [
            ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE'],
            true,
            ['own edit', 'own details', 'own delete', ...$allUserPages('inner')],
        ];
        yield 'groups' => [
            ['ROLE_ACCESS_GROUPS'],
            false,
            ['own edit', 'own details', ...$allGroupPages('group'), 'mixed group edit', 'mixed group users'],
        ];
        yield 'groups chrooted' => [
            ['ROLE_ACCESS_GROUPS'],
            true,
            ['own edit', 'own details', 'group edit', 'group users', 'mixed group edit', 'mixed group users'],
        ];
        yield 'superadmin' => [
            ['ROLE_SUPERADMIN'],
            false,
            [
                ...$allUserPages('own'), ...$allUserPages('plain'), ...$allUserPages('inner'), ...$allUserPages('privileged'),
                ...$allGroupPages('group'), ...$allGroupPages('mixed group'),
            ],
        ];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $granted cells expected to open, every other cell is expected to be denied
     *
     * @dataProvider actorProvider
     */
    public function testPagesGrantedToActor(array $roles, bool $chrooted, array $granted): void
    {
        $chroot = $this->createNode();
        $group = $this->createGroup();
        $mixedGroup = $this->createGroup();
        $plain = $this->createUser([])->addGroup($group);
        $inner = $this->createUser([], $this->createNode($chroot));
        $privileged = $this->createUser(['ROLE_ACCESS_NODES'])->addGroup($mixedGroup);
        $actor = $this->createUser($roles, $chrooted ? $chroot : null);
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($actor, 'main');

        $expected = [];
        $actual = [];
        foreach (['own' => $actor, 'plain' => $plain, 'inner' => $inner, 'privileged' => $privileged] as $label => $target) {
            foreach ($this->userPages($target, $group) as $page => $url) {
                $actual[$label.' '.$page] = $this->status($url);
            }
        }
        foreach (['group' => [$group, $plain], 'mixed group' => [$mixedGroup, $privileged]] as $label => [$item, $member]) {
            foreach ($this->groupPages($item, $member) as $page => $url) {
                $actual[$label.' '.$page] = $this->status($url);
            }
        }
        foreach (array_keys($actual) as $cell) {
            $expected[$cell] = \in_array($cell, $granted, true) ? 'granted' : 'denied';
        }

        self::assertSame($expected, $actual);
    }

    public function testGroupManagerOnlyAddsUsersWithinItsReach(): void
    {
        $group = $this->createGroup();
        $plain = $this->createUser([]);
        $privileged = $this->createUser(['ROLE_ACCESS_NODES']);
        $actor = $this->createUser(['ROLE_ACCESS_GROUPS']);
        $this->client->loginUser($actor, 'main');

        foreach ([$privileged, $actor] as $user) {
            $this->addGroupUser($group, $user);
            self::assertResponseStatusCodeSame(403);
        }
        $this->addGroupUser($group, $plain);
        self::assertResponseRedirects();

        $this->em()->clear();
        $members = $this->em()->find(Group::class, $group->getId())?->getUsers()->map(fn (User $user) => $user->getId())->toArray();
        self::assertSame([$plain->getId()], $members);
    }

    public function testUsersManagerCannotBulkDisableItsOwnAccount(): void
    {
        $actor = $this->createUser(['ROLE_ACCESS_USERS']);
        $this->client->loginUser($actor, 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/rz-admin/users/bulk-disable', ['bulk-disable' => [
            'id' => json_encode([$actor->getId()]),
            '_token' => $crawler->filter('input[name="bulk-disable[_token]"]')->attr('value'),
        ]]);

        self::assertResponseStatusCodeSame(403);
        $this->em()->clear();
        self::assertTrue($this->em()->find(User::class, $actor->getId())?->isEnabled());
    }

    private function addGroupUser(Group $group, User $user): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/groups/edit/'.$group->getId().'/users');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/rz-admin/groups/edit/'.$group->getId().'/users', ['form' => [
            'userId' => $user->getId(),
            '_token' => $crawler->filter('input[name="form[_token]"]')->attr('value'),
        ]]);
    }

    /**
     * @return array<string, string>
     */
    private function userPages(User $user, Group $group): array
    {
        $id = $user->getId();

        return array_combine(self::USER_PAGES, [
            '/rz-admin/users/edit/'.$id,
            '/rz-admin/users/edit/'.$id.'/details',
            '/rz-admin/users/edit/'.$id.'/security',
            '/rz-admin/users/edit/'.$id.'/roles',
            '/rz-admin/users/edit/'.$id.'/roles/ROLE_BACKEND_USER/remove',
            '/rz-admin/users/edit/'.$id.'/groups',
            '/rz-admin/users/edit/'.$id.'/groups/'.$group->getId().'/remove',
            '/rz-admin/users/delete/'.$id,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function groupPages(Group $group, User $member): array
    {
        $id = $group->getId();

        return array_combine(self::GROUP_PAGES, [
            '/rz-admin/groups/edit/'.$id,
            '/rz-admin/groups/edit/'.$id.'/roles',
            '/rz-admin/groups/edit/'.$id.'/roles/ROLE_BACKEND_USER/remove',
            '/rz-admin/groups/edit/'.$id.'/users',
            '/rz-admin/groups/edit/'.$id.'/users/'.$member->getId().'/remove',
            '/rz-admin/groups/delete/'.$id,
        ]);
    }

    private function status(string $url): string
    {
        $this->client->request('GET', $url);
        $status = $this->client->getResponse()->getStatusCode();
        $this->em()->clear();
        if ($status < 400) {
            return 'granted';
        }
        self::assertSame(403, $status, $url);

        return 'denied';
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('user-group-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function createGroup(): Group
    {
        $group = new Group();
        $group->setName('user-group-access-'.uniqid());
        $group->setRoles(['ROLE_BACKEND_USER']);
        $this->em()->persist($group);
        $this->em()->flush();
        $this->created[] = [Group::class, (int) $group->getId()];

        return $group;
    }

    private function createNode(?Node $parent = null): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $node = $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation, parent: $parent)
            ->getNode();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
