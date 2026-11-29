<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office node workflow honours each node permission separately:
 * trashing and restoring a node through the status endpoint requires the delete permission,
 * status and locked are only set at creation by users allowed to edit statuses,
 * and a node cannot be moved under itself or one of its descendants.
 */
final class NodeWorkflowGuardsTest extends WebTestCase
{
    private const STATUS_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'];

    private const MOVE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING'];

    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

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

    public function testStatusRoleAloneCannotTrashNode(): void
    {
        $node = $this->createNode('trash');
        $this->login(self::STATUS_ROLES);

        // Refused by a workflow transition blocker (the status endpoint does not map it to a client error).
        $this->postStatus($node, 'delete');
        self::assertFalse($this->client->getResponse()->isSuccessful());
        self::assertFalse($this->reload($node)->getStatus()->isDeleted());
    }

    public function testStatusRoleAloneCannotRestoreNode(): void
    {
        $node = $this->createNode('restore');
        $node->setStatus(NodeStatus::DELETED);
        $this->em()->flush();
        $this->login(self::STATUS_ROLES);

        $this->postStatus($node, 'undelete');
        self::assertFalse($this->client->getResponse()->isSuccessful());
        self::assertTrue($this->reload($node)->getStatus()->isDeleted());
    }

    public function testDeleteRoleCanTrashAndRestoreNode(): void
    {
        $node = $this->createNode('trash-ok');
        $this->login([...self::STATUS_ROLES, 'ROLE_ACCESS_NODES_DELETE']);

        $this->postStatus($node, 'delete');
        self::assertResponseStatusCodeSame(206);
        self::assertTrue($this->reload($node)->getStatus()->isDeleted());

        $this->postStatus($node, 'undelete');
        self::assertResponseStatusCodeSame(206);
        self::assertTrue($this->reload($node)->getStatus()->isDraft());
    }

    public function testStatusRoleCanStillPublishNode(): void
    {
        $node = $this->createNode('publish');
        $this->login(self::STATUS_ROLES);

        $this->postStatus($node, 'publish');
        self::assertResponseStatusCodeSame(206);
        self::assertTrue($this->reload($node)->getStatus()->isPublished());
    }

    public function testCreationCannotSetStatusFlagsWithoutStatusRole(): void
    {
        $parent = $this->createNode('parent');
        $this->login(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/add-child/'.$parent->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form#add-node-form')->form();
        self::assertFalse($form->has('childnode[status]'));
        self::assertFalse($form->has('childnode[locked]'));

        // Forged submission with the status fields.
        $values = $form->getPhpValues();
        $values['childnode']['title'] = $this->token.' forged';
        $values['childnode']['nodeTypeName'] = 'Page';
        $values['childnode']['status'] = (string) NodeStatus::PUBLISHED->value;
        $values['childnode']['locked'] = '1';
        $this->client->request('POST', '/rz-admin/nodes/add-child/'.$parent->getId(), $values);

        // Unknown fields invalidate the form: nothing is created.
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->childrenOf($parent));
    }

    public function testCreationWithoutStatusRoleCreatesDraft(): void
    {
        $parent = $this->createNode('parent-draft');
        $this->login(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);

        $children = $this->submitAddChild($parent, []);
        self::assertCount(1, $children);
        self::assertTrue($children[0]->getStatus()->isDraft());
    }

    public function testCreationWithStatusRoleCanPublish(): void
    {
        $parent = $this->createNode('parent-ok');
        $this->login(self::STATUS_ROLES);

        $children = $this->submitAddChild($parent, [
            'childnode[status]' => (string) NodeStatus::PUBLISHED->value,
            'childnode[locked]' => true,
        ]);
        self::assertCount(1, $children);
        self::assertTrue($children[0]->getStatus()->isPublished());
        self::assertTrue($children[0]->isLocked());
    }

    public function testNodeCannotBeMovedUnderItsDescendant(): void
    {
        $top = $this->createNode('top');
        $child = $this->createNode('child', $top);
        $grandChild = $this->createNode('grandchild', $child);
        $this->login(self::MOVE_ROLES);
        $csrf = $this->ajaxToken();

        foreach ([$child, $grandChild] as $descendant) {
            $this->postPosition($top, $descendant, $csrf);
            self::assertResponseStatusCodeSame(422);
            self::assertNull($this->reload($top)->getParent());
        }
    }

    public function testNodeCanStillBeMovedUnderAnotherBranch(): void
    {
        $node = $this->createNode('movable');
        $target = $this->createNode('target');
        $this->login(self::MOVE_ROLES);

        $this->postPosition($node, $target, $this->ajaxToken());
        self::assertResponseStatusCodeSame(206);
        self::assertSame($target->getId(), $this->reload($node)->getParent()?->getId());
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<Node>
     */
    private function submitAddChild(Node $parent, array $fields): array
    {
        $crawler = $this->client->request('GET', '/rz-admin/nodes/add-child/'.$parent->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form#add-node-form')->form();
        $form->setValues([
            'childnode[title]' => $this->token.' child',
            'childnode[nodeTypeName]' => 'Page',
            ...$fields,
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects();

        return $this->childrenOf($parent);
    }

    /**
     * @return list<Node>
     */
    private function childrenOf(Node $parent): array
    {
        $this->em()->clear();
        $children = $this->em()->getRepository(Node::class)->findBy(['parent' => $parent->getId()]);
        foreach ($children as $child) {
            $this->created[] = [Node::class, (int) $child->getId()];
        }

        return array_values($children);
    }

    private function postStatus(Node $node, string $transition): void
    {
        $this->client->request('POST', '/rz-admin/ajax/nodes/statuses', [
            '_action' => 'nodeChangeStatus',
            '_token' => $this->ajaxToken(),
            'nodeId' => $node->getId(),
            'statusName' => 'status',
            'statusValue' => $transition,
        ]);
    }

    private function postPosition(Node $node, Node $newParent, string $csrf): void
    {
        $this->client->request('POST', '/rz-admin/ajax/node/edit/'.$node->getId(), [
            '_action' => 'updatePosition',
            '_token' => $csrf,
            'newParent' => $newParent->getId(),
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
        $source->getNode()->setNodeName('wfg-'.$this->token.'-'.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source->getNode();
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername('node-workflow-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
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
