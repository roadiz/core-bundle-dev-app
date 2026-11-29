<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * A duplicated node keeps the realms of its source (and of its duplicated children),
 * and duplicating requires the right to create under the destination parent.
 */
final class NodeDuplicateAccessTest extends WebTestCase
{
    private const ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'];

    public function testDuplicatePageCopiesRealmNodes(): void
    {
        $client = self::createClient();
        [$source, $child, $realm] = $this->createProtectedTree();
        $client->loginUser($this->createUser(), 'main');

        $client->request('GET', '/rz-admin/nodes/duplicate/'.$source->getId());
        self::assertResponseRedirects();
        preg_match('#/nodes/edit/(\d+)#', (string) $client->getResponse()->headers->get('Location'), $matches);
        self::assertArrayHasKey(1, $matches);

        $this->assertDuplicateIsProtected((int) $matches[1], $source, $child, $realm);
    }

    public function testAjaxDuplicateCopiesRealmNodes(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$source, $child, $realm] = $this->createProtectedTree();
        $client->loginUser($this->createUser(), 'main');
        $before = $this->duplicateIds($source);

        $this->ajaxDuplicate($client, $source);
        self::assertResponseStatusCodeSame(206);

        $newIds = array_values(array_diff($this->duplicateIds($source), $before));
        self::assertCount(1, $newIds);
        $this->assertDuplicateIsProtected($newIds[0], $source, $child, $realm);
    }

    public function testDuplicatePageRequiresCreateOnParent(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $denied = $this->denyCreate();
        $chroot = $this->createNode();
        $node = $this->createNode($chroot);
        $denied['parentId'] = $chroot->getId();
        $client->loginUser($this->createUser($chroot), 'main');
        $before = $this->duplicateIds($node);

        $client->request('GET', '/rz-admin/nodes/duplicate/'.$node->getId());

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->duplicateIds($node));
    }

    public function testAjaxDuplicateRequiresCreateOnParent(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $denied = $this->denyCreate();
        $chroot = $this->createNode();
        $node = $this->createNode($chroot);
        $denied['parentId'] = $chroot->getId();
        $client->loginUser($this->createUser($chroot), 'main');
        $before = $this->duplicateIds($node);

        $this->ajaxDuplicate($client, $node);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->duplicateIds($node));
    }

    public function testDuplicateAtRootRequiresCreateAtRoot(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $denied = $this->denyCreate();
        $node = $this->createNode();
        $denied['root'] = true;
        $client->loginUser($this->createUser(), 'main');
        $before = $this->duplicateIds($node);

        $client->request('GET', '/rz-admin/nodes/duplicate/'.$node->getId());

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->duplicateIds($node));
    }

    private function assertDuplicateIsProtected(int $duplicateId, Node $source, Node $child, Realm $realm): void
    {
        $em = $this->em();
        $em->clear();
        $duplicate = $em->find(Node::class, $duplicateId);
        self::assertNotNull($duplicate);
        self::assertNotSame($source->getId(), $duplicate->getId());
        $duplicatedChild = $duplicate->getChildren()->first();
        self::assertInstanceOf(Node::class, $duplicatedChild);
        self::assertNotSame($child->getId(), $duplicatedChild->getId());

        self::assertSame(
            [[$realm->getId(), RealmInterface::INHERITANCE_ROOT]],
            $this->realmsOf($duplicate),
        );
        self::assertSame(
            [[$realm->getId(), RealmInterface::INHERITANCE_AUTO]],
            $this->realmsOf($duplicatedChild),
        );
    }

    /**
     * @return array<array{int|string|null, string}>
     */
    private function realmsOf(Node $node): array
    {
        return array_map(
            fn (RealmNode $realmNode) => [$realmNode->getRealm()->getId(), $realmNode->getInheritanceType()],
            $this->em()->getRepository(RealmNode::class)->findBy(['node' => $node]),
        );
    }

    /**
     * @return array<int> ids of the nodes sharing the parent of $node, except $node
     */
    private function duplicateIds(Node $node): array
    {
        $qb = $this->em()->createQueryBuilder()
            ->select('n.id')
            ->from(Node::class, 'n')
            ->andWhere('n.id != :id')
            ->setParameter('id', $node->getId());
        null === $node->getParent()
            ? $qb->andWhere('n.parent IS NULL')
            : $qb->andWhere('n.parent = :parent')->setParameter('parent', $node->getParent());

        return array_map('intval', array_column($qb->getQuery()->getScalarResult(), 'id'));
    }

    private function ajaxDuplicate(KernelBrowser $client, Node $node): void
    {
        $client->request('GET', '/rz-admin');
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches, 'ajaxToken must be present in the rendered dashboard');

        $client->request('POST', '/rz-admin/ajax/node/edit/'.$node->getId(), [
            '_action' => 'duplicate',
            '_token' => $matches[1],
        ]);
    }

    /**
     * Stands for a project voter refusing creation under the parent id or at root
     * set in the returned bag. Installed before the authorization checker is used.
     *
     * @return \ArrayObject<string, mixed>
     */
    private function denyCreate(): \ArrayObject
    {
        $container = self::getContainer();
        $denied = new \ArrayObject();
        $inner = new AuthorizationChecker(
            $container->get('security.token_storage'),
            $container->get('security.access.decision_manager'),
        );
        $container->set('security.authorization_checker', new class($inner, $denied) implements AuthorizationCheckerInterface {
            /**
             * @param \ArrayObject<string, mixed> $denied
             */
            public function __construct(private readonly AuthorizationChecker $inner, private readonly \ArrayObject $denied)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null): bool
            {
                if (NodeVoter::CREATE_AT_ROOT === $attribute && true === ($this->denied['root'] ?? false)) {
                    return false;
                }
                if (NodeVoter::CREATE === $attribute && $subject instanceof Node && $subject->getId() === ($this->denied['parentId'] ?? false)) {
                    return false;
                }

                return $this->inner->isGranted($attribute, $subject);
            }
        });

        return $denied;
    }

    /**
     * @return array{Node, Node, Realm}
     */
    private function createProtectedTree(): array
    {
        $source = $this->createNode();
        $child = $this->createNode($source);

        $realm = new Realm();
        $realm->setName('node-duplicate-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $this->em()->persist($realm);

        foreach ([[$source, RealmInterface::INHERITANCE_ROOT], [$child, RealmInterface::INHERITANCE_AUTO]] as [$node, $type]) {
            $realmNode = new RealmNode();
            $realmNode->setNode($node);
            $realmNode->setRealm($realm);
            $realmNode->setInheritanceType($type);
            $this->em()->persist($realmNode);
        }
        $this->em()->flush();

        return [$source, $child, $realm];
    }

    private function createNode(?Node $parent = null): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        return $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation, parent: $parent)
            ->getNode();
    }

    private function createUser(?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('node-duplicate-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (self::ROLES as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
