<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office node tree and node explorer stay inside the user chroot:
 * the Ajax tree requires read access on the requested parent node, the explorer
 * lists the chroot, its descendants and published nodes, the explorer list by ids
 * does not expose unpublished nodes outside the chroot (they are kept as anonymous
 * references), and a node reference field only accepts new published or readable nodes.
 * Nodes in the trash are listed and kept as references like any other unpublished node.
 */
final class NodeExplorerChrootTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token;
    private Node $chroot;
    private NodesSources $inside;
    private Node $outsideParent;
    private NodesSources $outside;
    private NodesSources $outsidePublished;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
        // Node offspring ids are cached.
        $this->clearAppCache();

        $this->chroot = $this->createSource('chroot')->getNode();
        $this->inside = $this->createSource('inside', $this->chroot);
        $this->outsideParent = $this->createSource('outparent')->getNode();
        $this->outside = $this->createSource('outside', $this->outsideParent);
        $this->outsidePublished = $this->createSource('outpublished', $this->outsideParent);
        $this->outsidePublished->getNode()->setStatus(Node::PUBLISHED);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Reverse order: users (they reference their chroot), then child nodes before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        $this->clearAppCache();

        parent::tearDown();
    }

    public function testTreeOfNodeOutsideChrootIsDenied(): void
    {
        $this->loginChrooted();

        $this->requestTree($this->outsideParent->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testTreeOfChrootListsItsChildren(): void
    {
        $this->loginChrooted();

        $tree = $this->requestTree($this->chroot->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $this->inside->getTitle(), $tree);
    }

    public function testTreeOfUnknownNodeFallsBackToChroot(): void
    {
        $this->loginChrooted();

        $tree = $this->requestTree(\PHP_INT_MAX);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString((string) $this->outsideParent->getNodeName(), $tree);
        self::assertStringNotContainsString((string) $this->outside->getTitle(), $tree);
    }

    public function testExplorerListsChrootAndPublishedNodesOnly(): void
    {
        $this->loginChrooted();

        foreach ([['search' => ''], ['search' => $this->token]] as $query) {
            $this->client->request('GET', '/rz-admin/ajax/nodes/explore', $query, [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $ids = array_column($this->json()['nodes'], 'id');

            self::assertContains($this->inside->getNode()->getId(), $ids);
            self::assertContains($this->chroot->getId(), $ids);
            self::assertContains($this->outsidePublished->getNode()->getId(), $ids);
            self::assertNotContains($this->outside->getNode()->getId(), $ids);
            self::assertNotContains($this->outsideParent->getId(), $ids);
            self::assertStringNotContainsString($this->token . ' outparent', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testExplorerListByIdsHidesUnpublishedNodesOutsideChroot(): void
    {
        $this->loginChrooted();

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getNode()->getId(),
            $this->outside->getNode()->getId(),
            $this->outsidePublished->getNode()->getId(),
        ], array_column($items, 'id'));
        self::assertSame($this->inside->getTitle(), $items[0]['title']);
        self::assertArrayHasKey('nodesEditPage', $items[0]);
        self::assertSame($this->outsidePublished->getTitle(), $items[2]['title']);

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($this->token . ' outside', $content);
        self::assertStringNotContainsString('xplr-' . $this->token . '-outside', $content);
        self::assertStringNotContainsString($this->token . ' outparent', $content);
        self::assertArrayNotHasKey('nodesEditPage', $items[1]);
    }

    public function testExplorerListByIdsIsUnchangedWithoutChroot(): void
    {
        $this->client->loginUser($this->createUser(), 'main');

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getTitle(),
            $this->outside->getTitle(),
            $this->outsidePublished->getTitle(),
        ], array_column($items, 'title'));
    }

    public function testReferenceFieldAcceptsPublishedNodeOutsideChroot(): void
    {
        $this->loginChrooted();

        $this->submitReferences([$this->outsidePublished->getNode()->getId()]);
        self::assertResponseIsSuccessful();
    }

    public function testReferenceFieldRejectsNewUnpublishedNodeOutsideChroot(): void
    {
        $this->loginChrooted();

        $this->submitReferences([$this->outside->getNode()->getId()]);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * References set by a user without chroot survive an untouched save by a chrooted user.
     */
    public function testReferenceFieldKeepsExistingNodesOutsideChroot(): void
    {
        $this->assertUntouchedSaveKeepsReferences([$this->outside->getNode(), $this->outsidePublished->getNode()]);
    }

    /**
     * References to nodes in the trash, inside or outside the chroot, survive an untouched save.
     */
    public function testReferenceFieldKeepsDeletedNodes(): void
    {
        $deletedInside = $this->createSource('deletedinside', $this->chroot)->getNode();
        $deletedInside->setStatus(Node::DELETED);
        $this->outside->getNode()->setStatus(Node::DELETED);
        $this->em()->flush();

        $this->assertUntouchedSaveKeepsReferences([$deletedInside, $this->outside->getNode()]);
    }

    public function testExplorerListByIdsKeepsDeletedNodes(): void
    {
        $this->outside->getNode()->setStatus(Node::DELETED);
        $this->em()->flush();
        $this->client->loginUser($this->createUser(), 'main');

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getNode()->getId(),
            $this->outside->getNode()->getId(),
            $this->outsidePublished->getNode()->getId(),
        ], array_column($items, 'id'));
        self::assertSame($this->outside->getTitle() . ' (Deleted)', $items[1]['title']);
        self::assertFalse($items[1]['isPublished']);
        self::assertSame($this->inside->getTitle(), $items[0]['title']);
    }

    public function testExplorerListByIdsHidesDeletedNodesOutsideChroot(): void
    {
        $this->inside->getNode()->setStatus(Node::DELETED);
        $this->outside->getNode()->setStatus(Node::DELETED);
        $this->em()->flush();
        $this->loginChrooted();

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getNode()->getId(),
            $this->outside->getNode()->getId(),
            $this->outsidePublished->getNode()->getId(),
        ], array_column($items, 'id'));
        self::assertSame($this->inside->getTitle() . ' (Deleted)', $items[0]['title']);
        self::assertArrayNotHasKey('nodesEditPage', $items[1]);
        self::assertStringNotContainsString($this->token . ' outside', (string) $this->client->getResponse()->getContent());
    }

    /**
     * The link edit form is submitted by a chrooted user as the back-office drawer does (initial ids,
     * then explorer list by ids, then one hidden input per listed item id), and references are checked
     * in database. MenuLink has no required field, so the form is valid and saved.
     *
     * @param list<Node> $targets
     */
    private function assertUntouchedSaveKeepsReferences(array $targets): void
    {
        $link = $this->createSource('link', $this->chroot, 'MenuLink');
        $field = $this->nodeType('MenuLink')->getFieldByName('link_internal_reference');
        self::assertInstanceOf(NodeTypeField::class, $field);
        $expectedIds = array_map(fn (Node $target) => $target->getId(), $targets);
        foreach ($targets as $position => $target) {
            $reference = new NodesToNodes($link->getNode(), $target, $field);
            $reference->setPosition($position + 1);
            $this->em()->persist($reference);
        }
        $this->em()->flush();
        $this->loginChrooted();

        $uri = sprintf('/rz-admin/nodes/edit/%d/source/%d', $link->getNode()->getId(), $link->getTranslation()->getId());
        $crawler = $this->client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        $drawer = $crawler->filter('form#edit-node-source-form div.drawer-widget.entity-node');
        self::assertCount(1, $drawer);
        self::assertSame($expectedIds, json_decode((string) $drawer->attr('data-initial-items'), true, 512, \JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/rz-admin/ajax/nodes/list', [
            '_action' => 'nodesByIds',
            'ids' => $expectedIds,
        ], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        // DrawerItem renders a hidden input only for items with an id.
        $submittedIds = array_values(array_filter(array_column($this->json()['items'], 'id')));

        $form = $crawler->filter('form#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        foreach ($submittedIds as $index => $id) {
            parse_str($drawer->attr('name') . '[' . $index . ']=' . $id, $input);
            $values = array_replace_recursive($values, $input);
        }
        $this->client->request('POST', $uri, $values, [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertSame('success', $this->json()['status']);

        $this->em()->clear();
        $references = $this->em()->getRepository(NodesToNodes::class)->findBy(
            ['nodeA' => $link->getNode()->getId(), 'fieldName' => $field->getName()],
            ['position' => 'ASC'],
        );
        self::assertSame($expectedIds, array_map(fn (NodesToNodes $ntn) => $ntn->getNodeB()->getId(), $references));
    }

    private function loginChrooted(): void
    {
        $this->client->loginUser($this->createUser($this->chroot), 'main');
    }

    private function requestTree(?int $parentNodeId): string
    {
        $this->client->request('GET', '/rz-admin/ajax/nodes/tree', [
            '_action' => 'requestNodeTree',
            'parentNodeId' => $parentNodeId,
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        if (!$this->client->getResponse()->isSuccessful()) {
            return '';
        }

        return (string) $this->json()['nodeTree'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requestList(): array
    {
        $this->client->request('GET', '/rz-admin/ajax/nodes/list', [
            'ids' => [
                $this->inside->getNode()->getId(),
                $this->outside->getNode()->getId(),
                $this->outsidePublished->getNode()->getId(),
            ],
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return $this->json()['items'];
    }

    /**
     * Submits the inside node source edit form with the given node references, as the
     * back-office does (Ajax): the form answers 2xx when references are accepted,
     * 403 when they are refused.
     *
     * @param list<int|null> $nodeIds
     */
    private function submitReferences(array $nodeIds): void
    {
        $uri = sprintf('/rz-admin/nodes/edit/%d/source/%d', $this->inside->getNode()->getId(), $this->inside->getTranslation()->getId());
        $form = $this->client->request('GET', $uri)->filter('form#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        $field = $this->nodeType('Page')->getFieldByName('node_references');
        self::assertInstanceOf(NodeTypeField::class, $field);
        $values[$form->getName()][$field->getVarName()] = $nodeIds;
        $this->client->request('POST', $uri, $values, [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function nodeType(string $name): NodeType
    {
        $nodeType = $this->service(NodeTypes::class)->get($name);
        self::assertInstanceOf(NodeType::class, $nodeType);

        return $nodeType;
    }

    private function createSource(string $suffix, ?Node $parent = null, string $nodeTypeName = 'Page'): NodesSources
    {
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);

        $source = $this->service(UniqueNodeGenerator::class)->generate(
            nodeType: $this->nodeType($nodeTypeName),
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setNodeName('xplr-' . $this->token . '-' . $suffix);
        $source->setTitle($this->token . ' ' . $suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function createUser(?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('node-explorer-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'] as $name) {
            $role = $this->em()->getRepository(Role::class)->findOneBy(['name' => $name]);
            self::assertInstanceOf(Role::class, $role);
            $user->addRoleEntity($role);
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function clearAppCache(): void
    {
        $cache = self::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }
}
