<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Symfony\Component\Workflow\TransitionBlocker;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/nodes/{id}/children` and `POST /api/admin/nodes` (NodeCreator): the parent is read as the node
 * item (404 outside the chroot), then CREATE (CREATE_AT_ROOT at the root) is voted.
 * `PATCH /api/admin/nodes/{id}` (NodeUpdater): EDIT_CONTENT, then a right per changed setting.
 * `POST /api/admin/nodes/{id}/move` (NodeMoverService): MOVE, then CREATE on the parent; unreadable references are 404.
 * `POST /api/admin/nodes/{id}/duplicate` (NodeDuplicatorService): DUPLICATE, then CREATE on the copy parent.
 * `POST /api/admin/nodes/{id}/{transition}` and `DELETE /api/admin/nodes/{id}` (NodeStatusTransitioner): EDIT_CONTENT
 * (DELETE), then the transition rights on each node.
 * `PUT /api/admin/nodes/{id}/tags` (NodeTagger): EDIT_TAGS, then ATTACH on each new tag.
 * `POST /api/admin/nodes/{id}/transtype` (NodeTranstyperService): TRANSTYPE.
 */
final class NodeWritesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $created = [];
    /** @var list<int> */
    private array $users = [];
    /** @var list<int> */
    private array $tags = [];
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
        foreach ($this->tags as $id) {
            $tag = $em->find(Tag::class, $id);
            if (null !== $tag) {
                $em->remove($tag);
                $em->flush();
            }
        }
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testEditorCreatesUnderParentAndAtRoot(): void
    {
        $parent = $this->createNode();

        $node = $this->post('/api/admin/nodes/'.$parent.'/children', Persona::EDITOR, [
            'nodeType' => 'Page',
            'locale' => $this->defaultTranslation()->getLocale(),
            'title' => 'API created page',
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['Page', $parent, 'API created page'], [$node['nodeType'], $node['parent'], $node['sources'][0]['title'] ?? null]);
        self::assertSame([$node['id']], $this->children($parent));

        $root = $this->post('/api/admin/nodes', Persona::EDITOR, ['nodeType' => 'Page']);
        self::assertResponseStatusCodeSame(201);
        self::assertNull($root['parent']);
    }

    public function testChrootedEditorIsLimitedToItsChroot(): void
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);
        $outside = $this->createNode();
        $outsideSibling = $this->createNode();

        $this->post('/api/admin/nodes/'.$outside.'/children', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page']);
        self::assertProblemJson(404);
        $this->post('/api/admin/nodes', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page']);
        self::assertProblemJson(403);
        // A sibling outside the chroot is not revealed either.
        $this->post('/api/admin/nodes/'.$chroot->getId().'/children', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page', 'placement' => ['position' => 'after', 'sibling' => $outsideSibling]]);
        self::assertProblemJson(404);
        self::assertSame([], $this->children($outside));

        $this->post('/api/admin/nodes/'.$chroot->getId().'/children', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page']);
        self::assertResponseStatusCodeSame(201);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $parent = $this->createNode();

        $this->post('/api/admin/nodes/'.$parent.'/children', Persona::EDITOR, ['nodeType' => 'Page'], readOnly: true);
        self::assertProblemJson(403);

        $result = $this->post('/api/admin/nodes/'.$parent.'/children?dryRun=1', Persona::EDITOR, ['nodeType' => 'Page'], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['changes' => [], 'warnings' => []], $result);
        self::assertSame([], $this->children($parent));

        // A dry run reports violations as the real request.
        $this->post('/api/admin/nodes/'.$parent.'/children?dryRun=1', Persona::EDITOR, ['nodeType' => 'Unknown'], readOnly: true);
        self::assertProblemJson(422);
    }

    public function testInvalidCreationsAreViolations(): void
    {
        $parent = $this->createNode();
        $menu = $this->createNode(nodeType: 'Menu');
        $stranger = $this->createNode();

        foreach ([
            'nodeType' => [$parent, ['nodeType' => 'Unknown']],
            'locale' => [$parent, ['nodeType' => 'Page', 'locale' => 'xx']],
            // Menu allows Menu, MenuLink and Page children only.
            'nodeType ' => [$menu, ['nodeType' => 'Neutral']],
            'placement.sibling' => [$parent, ['nodeType' => 'Page', 'placement' => ['position' => 'before', 'sibling' => $stranger]]],
            'placement.sibling ' => [$parent, ['nodeType' => 'Page', 'placement' => ['position' => 'after']]],
            'placement.position' => [$parent, ['nodeType' => 'Page', 'placement' => ['position' => 'middle']]],
        ] as $path => [$under, $body]) {
            $problem = $this->post('/api/admin/nodes/'.$under.'/children', Persona::EDITOR, $body);
            self::assertProblemJson(422);
            self::assertSame([trim($path)], array_column($problem['violations'], 'propertyPath'), $path);
        }
        self::assertSame([], $this->children($parent));
        self::assertSame([], $this->children($menu));
    }

    /**
     * Neutral nodes are hidden by default (nodesVisibleByDefault): another visibility needs the status right.
     */
    public function testNodeTypeVisibilityByDefault(): void
    {
        $parent = $this->createNode();
        $uri = '/api/admin/nodes/'.$parent.'/children';

        self::assertFalse($this->post($uri, Persona::EDITOR, ['nodeType' => 'Neutral'])['visible']);
        self::assertFalse($this->post($uri, Persona::EDITOR, ['nodeType' => 'Neutral', 'visible' => false])['visible']);
        self::assertTrue($this->post($uri, Persona::EDITOR, ['nodeType' => 'Page'])['visible']);
        $this->post($uri, Persona::EDITOR, ['nodeType' => 'Neutral', 'visible' => true]);
        self::assertProblemJson(403);
        $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'locked' => true]);
        self::assertProblemJson(403);

        $shown = $this->post($uri, Persona::PUBLISHER, ['nodeType' => 'Neutral', 'visible' => true, 'locked' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([true, true], [$shown['visible'], $shown['locked']]);
    }

    public function testPlacementBeforeAndAfterASibling(): void
    {
        $parent = $this->createNode();
        $a = $this->createNode($parent);
        $b = $this->createNode($parent);
        $uri = '/api/admin/nodes/'.$parent.'/children';

        $afterA = $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'placement' => ['position' => 'after', 'sibling' => $a]])['id'];
        $beforeA = $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'placement' => ['position' => 'before', 'sibling' => $a]])['id'];
        $first = $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'placement' => ['position' => 'first']])['id'];

        self::assertSame([$first, $beforeA, $a, $afterA, $b], $this->children($parent));
    }

    /**
     * The status right alone toggles visibility, not the TTL; only changed settings are voted.
     */
    public function testSettingsAreVotedPerChangedField(): void
    {
        $node = $this->createNode();
        $uri = '/api/admin/nodes/'.$node;
        $ttl = (int) $this->setting($node, 'ttl');

        $this->patch($uri, Persona::EDITOR, ['visible' => false]);
        self::assertProblemJson(403);
        // Unchanged, absent or null values are not voted; unknown properties are ignored.
        $same = $this->patch($uri, Persona::EDITOR, ['visible' => true, 'ttl' => null, 'unknown' => 1]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([true, $ttl], [$same['visible'], $same['ttl']]);

        self::assertFalse($this->patch($uri, Persona::PUBLISHER, ['visible' => false])['visible']);
        self::assertResponseStatusCodeSame(200);
        $this->patch($uri, Persona::PUBLISHER, ['visible' => true, 'ttl' => 5]);
        self::assertProblemJson(403);
        self::assertSame([0, $ttl], [(int) $this->setting($node, 'visible'), (int) $this->setting($node, 'ttl')]);

        $updated = $this->patch($uri, Persona::ADMIN, ['nodeName' => 'API Settings Node', 'dynamicNodeName' => false, 'ttl' => $ttl + 5, 'childrenOrder' => 'nodeName', 'childrenOrderDirection' => 'DESC']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['api-settings-node', false, $ttl + 5, 'nodeName', 'DESC'],
            [$updated['nodeName'], $updated['dynamicNodeName'], $updated['ttl'], $updated['childrenOrder'], $updated['childrenOrderDirection']],
        );
    }

    public function testChrootedEditorMayNotSetHome(): void
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);

        $this->patch('/api/admin/nodes/'.$chroot->getId(), Persona::EDITOR_CHROOTED, ['home' => true]);
        self::assertProblemJson(403);
        $this->patch('/api/admin/nodes/'.$this->createNode(), Persona::EDITOR_CHROOTED, ['visible' => false]);
        self::assertProblemJson(404);
    }

    public function testInvalidSettingsAreViolations(): void
    {
        $node = $this->createNode();
        $other = $this->createNode();
        $otherName = (string) $this->setting($other, 'node_name');

        foreach ([
            'nodeName' => ['nodeName' => $otherName],
            'childrenOrder' => ['childrenOrder' => 'title'],
            'ttl' => ['ttl' => -1],
        ] as $path => $body) {
            $problem = $this->patch('/api/admin/nodes/'.$node, Persona::ADMIN, $body);
            self::assertProblemJson(422);
            self::assertSame([$path], array_column($problem['violations'], 'propertyPath'), $path);
        }
        self::assertNotSame($otherName, $this->setting($node, 'node_name'));
    }

    public function testSettingsReadOnlyTokenMayOnlyDryRun(): void
    {
        $node = $this->createNode();
        $uri = '/api/admin/nodes/'.$node;

        $this->patch($uri, Persona::PUBLISHER, ['visible' => false], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->patch($uri.'?dryRun=1', Persona::PUBLISHER, ['visible' => false], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['nodes/'.$node.'/visible' => ['from' => true, 'to' => false]], []], [$result['changes'], $result['warnings']]);
        // A dry run votes as the real request.
        $this->patch($uri.'?dryRun=1', Persona::PUBLISHER, ['ttl' => 5], readOnly: true);
        self::assertProblemJson(403);
        self::assertSame(1, (int) $this->setting($node, 'visible'));
    }

    public function testSettingsNeedMergePatch(): void
    {
        $response = self::createClient()->request('PATCH', '/api/admin/nodes/'.$this->createNode(), [
            'auth_bearer' => self::personaApiToken(Persona::PUBLISHER)['secret'],
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => '{"visible": false}',
        ]);
        self::assertSame(415, $response->getStatusCode());
    }

    public function testMoveUnderParentAndAmongSiblings(): void
    {
        $parent = $this->createNode();
        $a = $this->createNode($parent);
        $b = $this->createNode($parent);
        $node = $this->createNode();
        $uri = '/api/admin/nodes/'.$node.'/move';

        $moved = $this->post($uri, Persona::ADMIN, ['parent' => $parent, 'after' => $a]);
        self::assertResponseStatusCodeSame(200);
        // Redirections are only created in prod, for a published node.
        self::assertSame([$node, $parent, []], [$moved['node']['id'], $moved['node']['parent'], $moved['redirections']]);
        self::assertSame([$a, $node, $b], $this->children($parent));

        // Without parent, the node stays under its current parent.
        $this->post($uri, Persona::ADMIN, ['before' => $a]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$node, $a, $b], $this->children($parent));

        self::assertNull($this->post($uri, Persona::ADMIN, ['parent' => null])['node']['parent']);
        self::assertSame([$a, $b], $this->children($parent));
    }

    public function testInvalidMovesAreViolations(): void
    {
        $node = $this->createNode();
        $child = $this->createNode($node);
        $target = $this->createNode();
        $stranger = $this->createNode();
        $locked = $this->createNode();
        $this->connection()->executeStatement('UPDATE nodes SET locked = 1 WHERE id = ?', [$locked]);
        $menu = $this->createNode(nodeType: 'Menu');
        $neutral = $this->createNode(nodeType: 'Neutral');

        foreach ([
            'locked' => [$locked, ['parent' => $target]],
            'parent' => [$node, ['parent' => $child]],
            'after' => [$node, ['parent' => $target, 'after' => $stranger]],
            // Menu allows Menu, MenuLink and Page children only.
            'parent ' => [$neutral, ['parent' => $menu]],
        ] as $path => [$moved, $body]) {
            $problem = $this->post('/api/admin/nodes/'.$moved.'/move', Persona::ADMIN, $body);
            self::assertProblemJson(422);
            self::assertSame([trim($path)], array_column($problem['violations'], 'propertyPath'), $path);
        }
        self::assertSame([], $this->children($target));
        self::assertSame([], $this->children($menu));
    }

    public function testChrootedMoverIsLimitedToItsChroot(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $insideTarget = $this->createNode($chroot);
        $outside = $this->createNode();
        $secret = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING'], $chroot);

        foreach ([
            [$inside, ['parent' => $outside]],
            [$inside, ['parent' => $chroot, 'after' => $outside]],
            [$outside, ['parent' => $insideTarget]],
        ] as [$moved, $body]) {
            $this->post('/api/admin/nodes/'.$moved.'/move', $secret, $body);
            self::assertProblemJson(404);
        }
        self::assertSame([], $this->children($outside));

        $this->post('/api/admin/nodes/'.$inside.'/move', $secret, ['parent' => $insideTarget]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$inside], $this->children($insideTarget));
    }

    public function testMoveReadOnlyTokenMayOnlyDryRun(): void
    {
        $node = $this->createNode();
        $target = $this->createNode();
        $uri = '/api/admin/nodes/'.$node.'/move';

        // Without the settings role, MOVE is refused.
        $this->post($uri, Persona::EDITOR, ['parent' => $target]);
        self::assertProblemJson(403);
        $this->post($uri, Persona::ADMIN, ['parent' => $target], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->post($uri.'?dryRun=1', Persona::ADMIN, ['parent' => $target], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['nodes/'.$node.'/parent' => ['from' => null, 'to' => $target]], []], [$result['changes'], $result['warnings']]);
        // Not in prod: addresses change, without any redirection.
        self::assertSame([1, []], [$result['addressEffects']['total'], $result['addressEffects']['redirections']]);
        self::assertSame([], $this->children($target));
    }

    public function testMoveRoleMovesWithoutSettingsRole(): void
    {
        $node = $this->createNode();
        $target = $this->createNode();
        $uri = '/api/admin/nodes/'.$node.'/move';

        $this->post($uri, $this->createUser(['ROLE_ACCESS_NODES']), ['parent' => $target]);
        self::assertProblemJson(403);
        $moved = $this->post($uri, $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_MOVE']), ['parent' => $target]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($target, $moved['node']['parent']);
        self::assertSame([$node], $this->children($target));
    }

    public function testDuplicateNextToOriginalAndPaste(): void
    {
        $parent = $this->createNode();
        $a = $this->createNode($parent);
        $child = $this->createNode($a);
        $b = $this->createNode($parent);
        $target = $this->createNode();
        $x = $this->createNode($target);
        $y = $this->createNode($target);

        $copy = $this->post('/api/admin/nodes/'.$a.'/duplicate', Persona::ADMIN, []);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$parent, 'draft'], [$copy['parent'], $copy['status']]);
        self::assertSame([$a, $copy['id'], $b], $this->children($parent));
        // Children are copied too.
        $copiedChildren = $this->children($copy['id']);
        self::assertCount(1, $copiedChildren);
        self::assertNotSame($child, $copiedChildren[0]);
        $this->created[] = $copiedChildren[0];

        $uri = '/api/admin/nodes/'.$b.'/duplicate';
        $last = $this->post($uri, Persona::ADMIN, ['parent' => $target])['id'];
        $before = $this->post($uri, Persona::ADMIN, ['parent' => $target, 'before' => $y])['id'];
        $after = $this->post($uri, Persona::ADMIN, ['parent' => $target, 'after' => $x])['id'];
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$x, $after, $before, $y, $last], $this->children($target));
    }

    public function testInvalidDuplicationsAreViolations(): void
    {
        $node = $this->createNode();
        $target = $this->createNode();
        $stranger = $this->createNode();
        $locked = $this->createNode();
        $this->connection()->executeStatement('UPDATE nodes SET locked = 1 WHERE id = ?', [$locked]);
        $menu = $this->createNode(nodeType: 'Menu');
        $neutral = $this->createNode(nodeType: 'Neutral');

        foreach ([
            'locked' => [$locked, ['parent' => $target]],
            'after' => [$node, ['parent' => $target, 'after' => $stranger]],
            // Menu allows Menu, MenuLink and Page children only.
            'parent' => [$neutral, ['parent' => $menu]],
        ] as $path => [$source, $body]) {
            $problem = $this->post('/api/admin/nodes/'.$source.'/duplicate', Persona::ADMIN, $body);
            self::assertProblemJson(422);
            self::assertSame([$path], array_column($problem['violations'], 'propertyPath'), $path);
        }
        self::assertSame([], $this->children($target));
        self::assertSame([], $this->children($menu));
    }

    public function testChrootedDuplicatorIsLimitedToItsChroot(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $outside = $this->createNode();
        $secret = $this->createUser(['ROLE_ACCESS_NODES'], $chroot);

        foreach ([
            [$outside, []],
            [$inside, ['parent' => $outside]],
            [$inside, ['after' => $outside]],
        ] as [$source, $body]) {
            $this->post('/api/admin/nodes/'.$source.'/duplicate', $secret, $body);
            self::assertProblemJson(404);
        }
        self::assertSame([], $this->children($outside));
        // The chroot itself may not be duplicated, nor copied at the root.
        $this->post('/api/admin/nodes/'.$chroot.'/duplicate', $secret, []);
        self::assertProblemJson(403);
        $this->post('/api/admin/nodes/'.$inside.'/duplicate', $secret, ['parent' => null]);
        self::assertProblemJson(403);

        $copy = $this->post('/api/admin/nodes/'.$inside.'/duplicate', $secret, []);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$inside, $copy['id']], $this->children($chroot));
    }

    public function testDuplicateReadOnlyTokenMayOnlyDryRun(): void
    {
        $parent = $this->createNode();
        $node = $this->createNode($parent);
        $uri = '/api/admin/nodes/'.$node.'/duplicate';

        $this->post($uri, Persona::ADMIN, [], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->post($uri.'?dryRun=1', Persona::ADMIN, [], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['changes' => [], 'warnings' => []], $result);
        self::assertSame([$node], $this->children($parent));
    }

    public function testPublisherPublishesAndEditorMayNot(): void
    {
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $uri = '/api/admin/nodes/'.$parent.'/publish';

        $this->post($uri, Persona::EDITOR, []);
        self::assertProblemJson(403);
        self::assertSame(NodeStatus::DRAFT->value, (int) $this->setting($parent, 'status'));

        $node = $this->post($uri, Persona::PUBLISHER, []);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$parent, 'published'], [$node['id'], $node['status']]);
        self::assertSame(NodeStatus::DRAFT->value, (int) $this->setting($child, 'status'));

        // Descendants only with recursive=1 (publish is enabled on a published node).
        $this->post($uri.'?recursive=1', Persona::PUBLISHER, []);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(NodeStatus::PUBLISHED->value, (int) $this->setting($child, 'status'));
    }

    public function testDisabledTransitionIsAViolation(): void
    {
        $node = $this->createNode();

        $problem = $this->post('/api/admin/nodes/'.$node.'/archive', Persona::ADMIN, []);
        self::assertProblemJson(422);
        self::assertSame([['status', TransitionBlocker::BLOCKED_BY_MARKING]], array_map(
            fn (array $violation) => [$violation['propertyPath'], $violation['code']],
            $problem['violations'],
        ));
        self::assertSame(NodeStatus::DRAFT->value, (int) $this->setting($node, 'status'));
    }

    public function testDeleterTrashesWithDescendantsAndUndeletes(): void
    {
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $uri = '/api/admin/nodes/'.$parent;

        $this->delete($uri, Persona::EDITOR);
        self::assertProblemJson(403);

        $this->delete($uri, Persona::DELETER);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([NodeStatus::DELETED->value, NodeStatus::DELETED->value], [(int) $this->setting($parent, 'status'), (int) $this->setting($child, 'status')]);
        $this->delete($uri, Persona::DELETER);
        self::assertProblemJson(422);

        // A deleted node is still readable, so that it can be restored.
        $node = $this->post($uri.'/undelete?recursive=1', Persona::DELETER, []);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('draft', $node['status']);
        self::assertSame(NodeStatus::DRAFT->value, (int) $this->setting($child, 'status'));
    }

    public function testTransitionReadOnlyTokenMayOnlyDryRun(): void
    {
        $node = $this->createNode();
        $uri = '/api/admin/nodes/'.$node;

        $this->post($uri.'/publish', Persona::ADMIN, [], readOnly: true);
        self::assertProblemJson(403);
        $this->delete($uri, Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);

        $result = $this->post($uri.'/publish?dryRun=1', Persona::ADMIN, [], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['changes' => ['nodes/'.$node.'/status' => ['from' => 'DRAFT', 'to' => 'PUBLISHED']], 'warnings' => []], $result);
        $result = $this->delete($uri.'?dryRun=1', Persona::ADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['changes' => ['nodes/'.$node.'/status' => ['from' => 'DRAFT', 'to' => 'DELETED']], 'warnings' => []], $result);
        self::assertSame(NodeStatus::DRAFT->value, (int) $this->setting($node, 'status'));
    }

    public function testChrootedPublisherIsLimitedToItsChroot(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $outside = $this->createNode();
        $secret = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS', 'ROLE_ACCESS_NODES_DELETE'], $chroot);

        $this->post('/api/admin/nodes/'.$outside.'/publish', $secret, []);
        self::assertProblemJson(404);
        $this->delete('/api/admin/nodes/'.$outside, $secret);
        self::assertProblemJson(404);
        self::assertSame(NodeStatus::DRAFT->value, (int) $this->setting($outside, 'status'));

        $this->post('/api/admin/nodes/'.$inside.'/publish', $secret, []);
        self::assertResponseStatusCodeSame(200);
    }

    public function testSetTagsKeepsOrderAndIsIdempotent(): void
    {
        $parent = $this->createNode();
        $node = $this->createNode($parent);
        [$a, $b, $c] = [$this->createTag(), $this->createTag(), $this->createTag()];
        $uri = '/api/admin/nodes/'.$node.'/tags';

        $result = $this->put($uri, Persona::EDITOR, ['tags' => [$b, $a, $b]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$b, $a], array_column($result['tags'], 'id'));
        self::assertSame([$b, $a], $this->tagIds($node));

        $this->put($uri, Persona::EDITOR, ['tags' => [$c, $b]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$c, $b], $this->tagIds($node));

        // The same list again changes nothing.
        self::assertSame(['changes' => [], 'warnings' => []], $this->put($uri.'?dryRun=1', Persona::EDITOR, ['tags' => [$c, $b]]));
        $this->put($uri, Persona::EDITOR, ['tags' => [$c, $b]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$c, $b], $this->tagIds($node));

        // Tags are listed on the item only, not in collections.
        $client = self::createClient();
        $token = self::personaApiToken(Persona::EDITOR)['secret'];
        $item = $client->request('GET', '/api/admin/nodes/'.$node, ['auth_bearer' => $token, 'headers' => ['Accept' => 'application/json']])->toArray();
        self::assertSame([$c, $b], array_column($item['tags'], 'id'));
        $collection = $client->request('GET', '/api/admin/nodes?parent='.$parent, ['auth_bearer' => $token])->toArray();
        self::assertSame([$node], array_column($collection['hydra:member'], 'id'));
        self::assertNull($collection['hydra:member'][0]['tags']);

        $this->put($uri, Persona::EDITOR, ['tags' => []]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->tagIds($node));
    }

    public function testTagsNeedEditTagsAndKnownTags(): void
    {
        $chroot = $this->createNode();
        $node = $this->createNode($chroot);
        $tag = $this->createTag();
        $uri = '/api/admin/nodes/'.$node.'/tags';

        $secret = $this->createUser(['ROLE_ACCESS_NODES'], $chroot);
        // READ needs ROLE_ACCESS_NODES, which EDIT_TAGS accepts: only the chroot node itself, readable but excluded from
        // EDIT_TAGS, is a 403.
        $this->put('/api/admin/nodes/'.$chroot.'/tags', $secret, ['tags' => [$tag]]);
        self::assertProblemJson(403);
        $this->put($uri, Persona::EDITOR, ['tags' => [$tag, 999999999]]);
        self::assertProblemJson(404);
        foreach ([[null], ['abc'], [[$tag]], [0]] as $tags) {
            $this->put($uri, Persona::EDITOR, ['tags' => $tags]);
            self::assertProblemJson(422);
        }
        $this->put($uri, Persona::EDITOR_CHROOTED, ['tags' => [$tag]]);
        self::assertProblemJson(404);
        self::assertSame([], $this->tagIds($node));

        // As in the back-office, ROLE_ACCESS_NODES alone may tag nodes and sees their tags.
        $result = $this->put($uri, $secret, ['tags' => [$tag]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$tag], array_column($result['tags'], 'id'));
        self::assertSame([$tag], $this->tagIds($node));
    }

    public function testTagsReadOnlyTokenMayOnlyDryRun(): void
    {
        $node = $this->createNode();
        $tag = $this->createTag();
        $uri = '/api/admin/nodes/'.$node.'/tags';

        $this->put($uri, Persona::EDITOR, ['tags' => [$tag]], readOnly: true);
        self::assertProblemJson(403);

        $result = $this->put($uri.'?dryRun=1', Persona::EDITOR, ['tags' => [$tag]], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['changes' => ['nodes/'.$node.'/tags' => ['from' => [], 'to' => [$tag]]], 'warnings' => []], $result);
        self::assertSame([], $this->tagIds($node));
    }

    public function testTranstypeKeepsIdAndValues(): void
    {
        $node = $this->createNode();
        $this->setContent($node, 'Kept content');

        $result = $this->post('/api/admin/nodes/'.$node.'/transtype', Persona::ADMIN, ['nodeType' => 'Article']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$node, 'Article', 'Kept content'], [$result['id'], $result['nodeType'], $result['sources'][0]['fields']['content'] ?? null]);

        foreach (['Article', 'Unknown'] as $nodeType) {
            $problem = $this->post('/api/admin/nodes/'.$node.'/transtype', Persona::ADMIN, ['nodeType' => $nodeType]);
            self::assertProblemJson(422);
            self::assertSame(['nodeType'], array_column($problem['violations'], 'propertyPath'), $nodeType);
        }
    }

    public function testTranstypeDryRunWarnsAndWritesNothing(): void
    {
        $node = $this->createNode();
        $this->setContent($node, 'Lost content');
        // Menu allows Menu, MenuLink and Page children only; MenuLink references accept Page and Article only.
        $this->createNode($node, 'Neutral');
        $this->createMenuLinkTo($node);
        $uri = '/api/admin/nodes/'.$node.'/transtype';

        // Without the settings role, TRANSTYPE is refused; a read-only token may only dry run.
        $this->post($uri, Persona::EDITOR, ['nodeType' => 'Menu']);
        self::assertProblemJson(403);
        $this->post($uri, Persona::ADMIN, ['nodeType' => 'Menu'], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->post($uri.'?dryRun=1', Persona::ADMIN, ['nodeType' => 'Menu'], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['nodes/'.$node.'/nodeType' => ['from' => 'Page', 'to' => 'Menu']], $result['changes']);
        $warnings = implode("\n", $result['warnings']);
        foreach (['content', 'link_internal_reference', 'Neutral'] as $expected) {
            self::assertStringContainsString($expected, $warnings);
        }
        self::assertSame('Page', $this->setting($node, 'nodetype_name'));
    }

    public function testChrootedTranstyperIsLimitedToItsChroot(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $outside = $this->createNode();
        $secret = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING'], $chroot);

        $this->post('/api/admin/nodes/'.$outside.'/transtype', $secret, ['nodeType' => 'Article']);
        self::assertProblemJson(404);
        self::assertSame('Page', $this->setting($outside, 'nodetype_name'));

        // A referencing node outside the chroot is neither shown nor counted.
        $this->createMenuLinkTo($inside);
        $uri = '/api/admin/nodes/'.$inside.'/transtype?dryRun=1';
        $warnings = $this->post($uri, $secret, ['nodeType' => 'Menu'])['warnings'];
        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('link_internal_reference', implode("\n", $warnings));
        self::assertStringContainsString('link_internal_reference', implode("\n", $this->post($uri, Persona::ADMIN, ['nodeType' => 'Menu'])['warnings']));

        $this->post('/api/admin/nodes/'.$inside.'/transtype', $secret, ['nodeType' => 'Article']);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * Creates a MenuLink at the root whose `link_internal_reference` field references the node.
     */
    private function createMenuLinkTo(int $node): void
    {
        $link = $this->createNode(nodeType: 'MenuLink');
        $field = static::getContainer()->get(NodeTypes::class)->get('MenuLink')?->getFieldByName('link_internal_reference');
        self::assertNotNull($field);
        $em = $this->em();
        $em->persist(new NodesToNodes($em->find(Node::class, $link) ?? throw new \LogicException(), $em->find(Node::class, $node) ?? throw new \LogicException(), $field));
        $em->flush();
    }

    private function setContent(int $node, string $content): void
    {
        $source = $this->em()->find(Node::class, $node)?->getNodeSources()->first();
        self::assertInstanceOf(NSPage::class, $source);
        $source->setContent($content);
        $this->em()->flush();
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles, ?int $chroot = null): string
    {
        $user = new User();
        $user->setUsername('node-writes-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot(null !== $chroot ? $this->em()->find(Node::class, $chroot) : null);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'node writes test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patch(string $uri, Persona $persona, array $body, bool $readOnly = false): array
    {
        $this->em()->clear();

        return self::createClient()->request('PATCH', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/merge-patch+json'],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ])->toArray(false);
    }

    private function setting(int $node, string $column): mixed
    {
        return $this->connection()->fetchOne('SELECT '.$column.' FROM nodes WHERE id = ?', [$node]);
    }

    /**
     * @param Persona|string       $persona a persona, or a personal token secret
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $uri, Persona|string $persona, array $body, bool $readOnly = false): array
    {
        $this->em()->clear();
        $response = self::createClient()->request('POST', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/json'],
            'json' => (object) $body,
        ]);
        $result = $response->toArray(false);
        if (201 === $response->getStatusCode()) {
            $this->created[] = (int) $result['id'];
        }

        return $result;
    }

    /**
     * @param Persona|string       $persona a persona, or a personal token secret
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function put(string $uri, Persona|string $persona, array $body, bool $readOnly = false): array
    {
        $this->em()->clear();

        return self::createClient()->request('PUT', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/json'],
            'json' => (object) $body,
        ])->toArray(false);
    }

    /**
     * @return list<int> tag ids of the node, in order
     */
    private function tagIds(int $node): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT tag_id FROM nodes_tags WHERE node_id = ? ORDER BY position', [$node]));
    }

    private function createTag(): int
    {
        $tag = new Tag();
        $tag->setTagName('node-writes-'.uniqid());
        $this->em()->persist($tag);
        $this->em()->flush();
        $id = (int) $tag->getId();
        $this->tags[] = $id;

        return $id;
    }

    /**
     * @param Persona|string $persona a persona, or a personal token secret
     *
     * @return array<string, mixed> empty for a 204
     */
    private function delete(string $uri, Persona|string $persona, bool $readOnly = false): array
    {
        $this->em()->clear();
        $response = self::createClient()->request('DELETE', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/json'],
        ]);

        return 204 === $response->getStatusCode() ? [] : $response->toArray(false);
    }

    /**
     * @return list<int> children ids by position
     */
    private function children(int $parentId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM nodes WHERE parent_node_id = ? ORDER BY position', [$parentId]));
    }

    private function createNode(?int $parent = null, string $nodeType = 'Page'): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get($nodeType);
        self::assertNotNull($type);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $this->defaultTranslation(),
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->created[] = $id;

        return $id;
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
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
