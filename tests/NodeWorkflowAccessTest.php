<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office node status changes grant and deny access from the node roles:
 * the status endpoint needs the status role, then the workflow guards need the nodes role
 * plus the status role (publish, archive) or the delete role (delete, undelete),
 * and a locked node never changes its status, even inside a recursive deletion.
 */
final class NodeWorkflowAccessTest extends WebTestCase
{
    private const array ROLE_SETS = [
        'backend user only' => [],
        'nodes' => ['ROLE_ACCESS_NODES'],
        'status only' => ['ROLE_ACCESS_NODES_STATUS'],
        'delete only' => ['ROLE_ACCESS_NODES_DELETE'],
        'nodes + status' => ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'],
        'nodes + delete' => ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_DELETE'],
        'nodes + status + delete' => ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS', 'ROLE_ACCESS_NODES_DELETE'],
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
        // Reverse order: users first, then child nodes before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * Status code of the status endpoint for each role set: 403 unless the actor is granted
     * every attribute of the transition (the content, status or delete rights the workflow guards vote).
     *
     * @return iterable<string, array{string, NodeStatus, NodeStatus, array<string, int>}>
     */
    public static function transitionProvider(): iterable
    {
        $statusTransition = [
            'backend user only' => 403,
            'nodes' => 403,
            'status only' => 403,
            'delete only' => 403,
            'nodes + status' => 206,
            'nodes + delete' => 403,
            'nodes + status + delete' => 206,
            'superadmin' => 206,
        ];
        $deleteTransition = [
            ...$statusTransition,
            'nodes + status' => 403,
        ];

        yield 'publish' => ['publish', NodeStatus::DRAFT, NodeStatus::PUBLISHED, $statusTransition];
        yield 'reject' => ['reject', NodeStatus::PUBLISHED, NodeStatus::DRAFT, $statusTransition];
        yield 'review' => ['review', NodeStatus::DRAFT, NodeStatus::PENDING, $statusTransition];
        yield 'archive' => ['archive', NodeStatus::PUBLISHED, NodeStatus::ARCHIVED, $statusTransition];
        yield 'unarchive' => ['unarchive', NodeStatus::ARCHIVED, NodeStatus::DRAFT, $statusTransition];
        yield 'delete' => ['delete', NodeStatus::DRAFT, NodeStatus::DELETED, $deleteTransition];
        yield 'undelete' => ['undelete', NodeStatus::DELETED, NodeStatus::DRAFT, $deleteTransition];
    }

    /**
     * @dataProvider transitionProvider
     *
     * @param array<string, int> $expected
     */
    public function testStatusEndpointIsGrantedFromNodeRoles(string $transition, NodeStatus $from, NodeStatus $to, array $expected): void
    {
        $node = $this->createNode($transition);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->setStatus($node, $from);
            $this->login($roles);
            $this->postStatus($node, $transition);

            self::assertResponseStatusCodeSame($expected[$label], $label);
            self::assertSame(
                206 === $expected[$label] ? $to : $from,
                $this->reload($node)->getStatus(),
                $label
            );
        }
    }

    /**
     * @dataProvider transitionProvider
     */
    public function testLockedNodeKeepsItsStatus(string $transition, NodeStatus $from): void
    {
        $node = $this->createNode('locked-'.$transition);
        $this->setStatus($node, $from, true);
        $this->login(['ROLE_SUPERADMIN']);

        $this->postStatus($node, $transition);

        self::assertResponseStatusCodeSame(400);
        self::assertSame($from, $this->reload($node)->getStatus());
    }

    public function testChrootedUserCannotChangeItsChrootStatus(): void
    {
        $chroot = $this->createNode('chroot');
        $child = $this->createNode('chroot-child', $chroot);
        $this->login(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'], $chroot);

        $this->postStatus($chroot, 'publish');
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($chroot)->getStatus()->isDraft());

        $this->postStatus($child, 'publish');
        self::assertResponseStatusCodeSame(206);
        self::assertTrue($this->reload($child)->getStatus()->isPublished());
    }

    /**
     * Status code of the GET page for each role set: 403 unless the actor is granted the page role
     * and every attribute of the transition, else the confirmation form.
     *
     * @return iterable<string, array{string, NodeStatus, array<string, int>}>
     */
    public static function pageProvider(): iterable
    {
        yield 'delete' => ['/rz-admin/nodes/delete/{node}', NodeStatus::DRAFT, [
            'backend user only' => 403,
            'nodes' => 403,
            'status only' => 403,
            'delete only' => 403,
            'nodes + status' => 403,
            'nodes + delete' => 200,
            'nodes + status + delete' => 200,
            'superadmin' => 200,
        ]];
        yield 'undelete' => ['/rz-admin/nodes/undelete/{node}', NodeStatus::DELETED, [
            'backend user only' => 403,
            'nodes' => 403,
            'status only' => 403,
            'delete only' => 403,
            'nodes + status' => 403,
            'nodes + delete' => 200,
            'nodes + status + delete' => 200,
            'superadmin' => 200,
        ]];
        yield 'publish all' => ['/rz-admin/nodes/publish-all/{node}', NodeStatus::DRAFT, [
            'backend user only' => 403,
            'nodes' => 403,
            'status only' => 403,
            'delete only' => 403,
            'nodes + status' => 200,
            'nodes + delete' => 403,
            'nodes + status + delete' => 200,
            'superadmin' => 200,
        ]];
    }

    /**
     * @dataProvider pageProvider
     *
     * @param array<string, int> $expected
     */
    public function testPageIsGrantedFromNodeRoles(string $page, NodeStatus $from, array $expected): void
    {
        $node = $this->createNode('page');
        $this->setStatus($node, $from);
        $url = str_replace('{node}', (string) $node->getId(), $page);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->login($roles);
            $this->client->request('GET', $url);

            self::assertResponseStatusCodeSame($expected[$label], $label);
        }
    }

    public function testRecursiveDeletionLeavesLockedChildIntact(): void
    {
        $parent = $this->createNode('recursive');
        $locked = $this->createNode('recursive-locked', $parent);
        $sibling = $this->createNode('recursive-sibling', $parent);
        $this->setStatus($locked, NodeStatus::PUBLISHED, true);
        $this->login(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_DELETE']);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/delete/'.$parent->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form')->reduce(
            fn ($form) => $form->filter('[name$="[nodeId]"]')->count() > 0
        )->form());
        self::assertResponseRedirects();

        self::assertTrue($this->reload($parent)->getStatus()->isDeleted());
        self::assertTrue($this->reload($sibling)->getStatus()->isDeleted());
        self::assertTrue($this->reload($locked)->getStatus()->isPublished());
    }

    /**
     * Publishing a node whose source unpublication date is past leaves a warning flash,
     * from the status endpoint, the bulk status page and the publish-all page.
     */
    public function testPublishingNodeWithPastUnpublicationDateWarns(): void
    {
        $this->login(['ROLE_SUPERADMIN']);

        $node = $this->createExpiredNode('warn-ajax');
        $this->postStatus($node, 'publish');
        self::assertResponseStatusCodeSame(206);
        $this->assertUnpublicationWarning($node);

        $node = $this->createExpiredNode('warn-bulk');
        $crawler = $this->client->request('GET', '/rz-admin/nodes/bulk-status', ['statusForm' => [
            'nodesIds' => json_encode([$node->getId()]),
            'status' => 'publish',
            'referer' => '/rz-admin/nodes',
        ]]);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="statusForm"]')->form());
        self::assertResponseRedirects();
        $this->assertUnpublicationWarning($node);

        $node = $this->createExpiredNode('warn-all');
        $crawler = $this->client->request('GET', '/rz-admin/nodes/publish-all/'.$node->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form.uk-form-stacked')->form());
        self::assertResponseRedirects();
        $this->assertUnpublicationWarning($node);
    }

    private function createExpiredNode(string $suffix): Node
    {
        $node = $this->createNode($suffix);
        $source = $node->getNodeSources()->first() ?: throw new \LogicException('No source.');
        $source->setUnpublishedAt(new \DateTime('-1 day'));
        $this->em()->flush();

        return $node;
    }

    private function assertUnpublicationWarning(Node $node): void
    {
        self::assertTrue($this->reload($node)->getStatus()->isPublished());
        // Flashes are not read between requests here: earlier warnings stay in the bag.
        $warnings = array_values(array_filter(
            $this->client->getRequest()->getSession()->getFlashBag()->peek('warning'),
            fn (string $warning) => str_contains($warning, '#'.$node->getId().' '),
        ));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('unpublication date', $warnings[0]);
    }

    private function postStatus(Node $node, string $transition): void
    {
        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/statuses', [
            'csrfToken' => $this->ajaxToken(),
            'nodeId' => $node->getId(),
            'statusName' => 'status',
            'statusValue' => $transition,
        ]);
    }

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
    }

    private function setStatus(Node $node, NodeStatus $status, bool $locked = false): void
    {
        $node = $this->reload($node);
        $node->setStatus($status);
        $node->setLocked($locked);
        $this->em()->flush();
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function createNode(string $suffix, ?Node $parent = null): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        if (null !== $parent) {
            $parent = $this->em()->find(Node::class, $parent->getId());
        }
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setNodeName('nwa-'.$this->token.'-'.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source->getNode();
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles, ?Node $chroot = null): void
    {
        $user = new User();
        $user->setUsername('node-workflow-access-'.uniqid().'@test.test');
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

        $this->client->loginUser($user, 'main');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
