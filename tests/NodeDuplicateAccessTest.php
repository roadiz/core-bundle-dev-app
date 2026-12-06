<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * A duplicated node keeps the realms of its source (and of its duplicated children),
 * and duplicating requires the right to create under the destination parent.
 */
final class NodeDuplicateAccessTest extends WebTestCase
{
    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'];

    public function testDuplicatePageCopiesRealmNodes(): void
    {
        $client = self::createClient();
        [$source, $child, $realm] = $this->createProtectedTree();
        $client->loginUser($this->createUser(), 'main');

        $crawler = $client->request('GET', '/rz-admin/nodes/duplicate/'.$source->getId());
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('button.uk-button-warning[type=submit]')->form());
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

        $client->request('GET', '/rz-admin/nodes/duplicate/'.$node->getId());

        self::assertResponseStatusCodeSame(403);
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

        $client->request('GET', '/rz-admin/nodes/duplicate/'.$node->getId());

        self::assertResponseStatusCodeSame(403);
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

        $client->jsonRequest('POST', '/rz-admin/ajax/nodes/duplicate', [
            'csrfToken' => $matches[1],
            'nodeId' => $node->getId(),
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
        $container->set('security.authorization_checker', new readonly class($inner, $denied) implements AuthorizationCheckerInterface {
            /**
             * @param \ArrayObject<string, mixed> $denied
             */
            public function __construct(private AuthorizationChecker $inner, private \ArrayObject $denied)
            {
            }

            #[\Override]
            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                return !NodeDuplicateAccessTest::isDenied($this->denied, $attribute, $subject)
                    && $this->inner->isGranted($attribute, $subject, $accessDecision);
            }
        });
        // Application services vote for an explicit actor through the access decision manager.
        $container->set(ActorAuthorizationChecker::class, new ActorAuthorizationChecker(
            new readonly class($container->get('security.access.decision_manager'), $denied) implements AccessDecisionManagerInterface {
                /**
                 * @param \ArrayObject<string, mixed> $denied
                 */
                public function __construct(private AccessDecisionManagerInterface $inner, private \ArrayObject $denied)
                {
                }

                #[\Override]
                public function decide(TokenInterface $token, array $attributes, mixed $object = null, ?AccessDecision $accessDecision = null): bool
                {
                    return !NodeDuplicateAccessTest::isDenied($this->denied, $attributes[0] ?? null, $object)
                        && $this->inner->decide($token, $attributes, $object, $accessDecision);
                }
            }
        ));

        return $denied;
    }

    /**
     * @param \ArrayObject<string, mixed> $denied
     */
    public static function isDenied(\ArrayObject $denied, mixed $attribute, mixed $subject): bool
    {
        return (NodeVoter::CREATE_AT_ROOT === $attribute && true === ($denied['root'] ?? false))
            || (NodeVoter::CREATE === $attribute && $subject instanceof Node && $subject->getId() === ($denied['parentId'] ?? false));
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
        $realm->setRole('ROLE_NODE_DUPLICATE_TEST');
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
        $user->setUserRoles(self::ROLES);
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
