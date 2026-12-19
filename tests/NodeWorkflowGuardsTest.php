<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Back-office node workflow honours each node permission separately:
 * trashing and restoring a node through the status endpoint requires the delete permission,
 * status, locked, shadow and hideChildren are only set at creation by users allowed to edit statuses
 * under the new node parent (a project NodeVoter is honoured), the visibility being the node-type default,
 * and a node cannot be moved under itself, one of its descendants or an existing cycle.
 */
final class NodeWorkflowGuardsTest extends WebTestCase
{
    private const array STATUS_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'];

    private const array MOVE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING'];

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

    public function testStatusRoleAloneCannotTrashNode(): void
    {
        $node = $this->createNode('trash');
        $this->login(self::STATUS_ROLES);

        // Refused: delete needs the delete right.
        $this->postStatus($node, 'delete');
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->reload($node)->getStatus()->isDeleted());
    }

    public function testStatusRoleAloneCannotRestoreNode(): void
    {
        $node = $this->createNode('restore');
        $node->setStatus(NodeStatus::DELETED);
        $this->em()->flush();
        $this->login(self::STATUS_ROLES);

        $this->postStatus($node, 'undelete');
        self::assertResponseStatusCodeSame(403);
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
        self::assertFalse($form->has('childnode[shadow]'));

        // Forged submission with the status fields.
        $values = $form->getPhpValues();
        $values['childnode']['title'] = $this->token.' forged';
        $values['childnode']['nodeTypeName'] = 'Page';
        $values['childnode']['status'] = (string) NodeStatus::PUBLISHED->value;
        $values['childnode']['locked'] = '1';
        $values['childnode']['shadow'] = '1';
        $this->client->request('POST', '/rz-admin/nodes/add-child/'.$parent->getId(), $values);

        // Unknown fields invalidate the form: nothing is created.
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->childrenOf($parent));
    }

    public function testCreationCannotSetDisplayFlagsWithoutStatusRole(): void
    {
        $parent = $this->createNode('parent-display');
        $this->login(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/add-child/'.$parent->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form#add-node-form')->form();
        self::assertFalse($form->has('childnode[visible]'));
        self::assertFalse($form->has('childnode[hideChildren]'));

        // Forged submission with the display fields.
        $values = $form->getPhpValues();
        $values['childnode']['title'] = $this->token.' forged display';
        $values['childnode']['nodeTypeName'] = 'Page';
        $values['childnode']['hideChildren'] = '1';
        $this->client->request('POST', '/rz-admin/nodes/add-child/'.$parent->getId(), $values);

        // Unknown fields invalidate the form: nothing is created.
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->childrenOf($parent));

        // A regular submission keeps the default display flags.
        $children = $this->submitAddChild($parent, []);
        self::assertCount(1, $children);
        self::assertTrue($children[0]->isVisible());
        self::assertFalse($children[0]->isHidingChildren());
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
            'childnode[hideChildren]' => true,
        ]);
        self::assertCount(1, $children);
        self::assertTrue($children[0]->getStatus()->isPublished());
        self::assertTrue($children[0]->isLocked());
        self::assertTrue($children[0]->isHidingChildren());
    }

    public function testCreationHonoursStricterStatusVoter(): void
    {
        // Before any service uses the authorization checker.
        $this->denyEditStatusOn('wfg-'.$this->token.'-strict-parent');
        $parent = $this->createNode('strict-parent');
        $this->login(self::STATUS_ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/add-child/'.$parent->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form#add-node-form')->form();
        self::assertFalse($form->has('childnode[status]'));
        self::assertFalse($form->has('childnode[locked]'));
        self::assertFalse($form->has('childnode[shadow]'));

        $values = $form->getPhpValues();
        $values['childnode']['title'] = $this->token.' forged strict';
        $values['childnode']['nodeTypeName'] = 'Page';
        $values['childnode']['status'] = (string) NodeStatus::PUBLISHED->value;
        $this->client->request('POST', '/rz-admin/nodes/add-child/'.$parent->getId(), $values);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->childrenOf($parent));
    }

    public function testChrootedStatusUserCanPublishChildOfChroot(): void
    {
        $chroot = $this->createNode('chroot');
        $this->login(self::STATUS_ROLES, $chroot);

        $children = $this->submitAddChild($chroot, [
            'childnode[status]' => (string) NodeStatus::PUBLISHED->value,
        ]);
        self::assertCount(1, $children);
        self::assertTrue($children[0]->getStatus()->isPublished());
    }

    public function testNodeCannotBeMovedUnderItsDescendant(): void
    {
        $top = $this->createNode('top');
        $child = $this->createNode('child', $top);
        $grandChild = $this->createNode('grandchild', $child);
        $this->login(self::MOVE_ROLES);
        $csrf = $this->ajaxToken();

        foreach ([$child, $grandChild] as $descendant) {
            $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/position', [
                'csrfToken' => $csrf,
                'id' => $top->getId(),
                'newParentId' => $descendant->getId(),
            ]);
            self::assertResponseStatusCodeSame(422);
            self::assertNull($this->reload($top)->getParent());
        }
    }

    public function testMoveUnderExistingCycleIsRefused(): void
    {
        // A cycle left in the database by an earlier move must not loop forever.
        set_time_limit(30);
        $first = $this->createNode('cycle-a');
        $second = $this->createNode('cycle-b', $first);
        $node = $this->createNode('cycle-node');
        $em = $this->em();
        $em->find(Node::class, $first->getId())?->setParent($em->find(Node::class, $second->getId()));
        $em->flush();
        $this->login(self::MOVE_ROLES);

        try {
            $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/position', [
                'csrfToken' => $this->ajaxToken(),
                'id' => $node->getId(),
                'newParentId' => $first->getId(),
            ]);
            self::assertResponseStatusCodeSame(422);
            self::assertNull($this->reload($node)->getParent());
        } finally {
            set_time_limit(0);
            // Break the cycle so that tearDown can remove both nodes.
            $this->reload($first)->setParent(null);
            $this->em()->flush();
        }
    }

    public function testNodeCanStillBeMovedUnderAnotherBranch(): void
    {
        $node = $this->createNode('movable');
        $target = $this->createNode('target');
        $this->login(self::MOVE_ROLES);

        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/position', [
            'csrfToken' => $this->ajaxToken(),
            'id' => $node->getId(),
            'newParentId' => $target->getId(),
        ]);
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
        // Created children are drafts: read them without status filtering.
        $children = static::getContainer()->get(AllStatusesNodeRepository::class)->findBy(['parent' => $parent->getId()]);
        foreach ($children as $child) {
            $this->created[] = [Node::class, (int) $child->getId()];
        }

        return array_values($children);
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
     * Simulates a project NodeVoter that is stricter than the default one:
     * EDIT_STATUS is denied on the node with the given name, whatever the user roles.
     */
    private function denyEditStatusOn(string $deniedNodeName): void
    {
        $container = static::getContainer();
        $checker = new AuthorizationChecker(
            $container->get('security.token_storage'),
            $container->get('security.access.decision_manager'),
        );
        $container->set('security.authorization_checker', new class($checker, $deniedNodeName) implements AuthorizationCheckerInterface {
            public function __construct(private readonly AuthorizationCheckerInterface $inner, private readonly string $deniedNodeName)
            {
            }

            #[\Override]
            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                if (NodeVoter::EDIT_STATUS === $attribute && $subject instanceof Node && $subject->getNodeName() === $this->deniedNodeName) {
                    return false;
                }

                return $this->inner->isGranted($attribute, $subject, $accessDecision);
            }
        });
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles, ?Node $chroot = null): void
    {
        $user = new User();
        $user->setUsername('node-workflow-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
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
