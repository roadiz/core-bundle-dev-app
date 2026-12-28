<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use App\Tests\Helper\SharedBlockTrait;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\NodeTranslator;
use RZ\Roadiz\CoreBundle\Node\SharedBlockManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Zenstruck\Foundry\Test\Factories;

/**
 * Writes of shared blocks (SharedBlockManager): `POST /api/admin/nodes/{id}/placements`, `/share` and `/unpack`, and
 * `DELETE /api/admin/nodes/{id}?placements=1`. Dev fixtures: AliasBlock, whose `block` field takes BasicBlock,
 * GroupBlock and ArticleFeedBlock, and one SharedBlocks container at the root.
 */
final class SharedBlockWritesTest extends ApiTestCase
{
    use DoctrineTrait;
    use Factories;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use SharedBlockTrait;

    protected static ?bool $alwaysBootKernel = true;

    private int $maxNodeId = 0;
    private int $maxLogId = 0;
    /** @var list<array{class-string, int}> */
    private array $entities = [];
    /** @var list<int> ids of the nodes whose node-sources are updated, or with a transition, in order */
    private array $purged = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->maxNodeId = (int) $this->connection()->fetchOne('SELECT MAX(id) FROM nodes');
        $this->maxLogId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->em()->clear();
        foreach ($this->entities as [$class, $id]) {
            $entity = $this->em()->find($class, $id);
            if (null !== $entity) {
                $this->em()->remove($entity);
                $this->em()->flush();
            }
        }
        $this->connection()->executeStatement('DELETE FROM nodes WHERE id > ?', [$this->maxNodeId]);
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);
        static::getContainer()->get('cache.app')->clear();

        parent::tearDown();
    }

    public function testPlaceASharedBlockInCommonTranslations(): void
    {
        $page = $this->translated($this->make('Page'), 'fr', 'Page FR');
        $sibling = $this->make('BasicBlock', $page);
        $block = $this->translated($this->make('GroupBlock', $this->container(), title: 'Block EN'), 'fr', 'Block FR');
        $uri = $this->uri($page, 'placements');
        $body = ['sharedBlock' => $block->getId(), 'placement' => ['position' => 'before', 'sibling' => $sibling->getId()]];

        $count = $this->countNodes();
        self::assertSame(['changes' => [], 'warnings' => []], $this->request('POST', $uri.'?dryRun=1', Persona::EDITOR, $body, readOnly: true));
        self::assertResponseStatusCodeSame(200);
        $this->request('POST', $uri, Persona::EDITOR, $body, readOnly: true);
        self::assertProblemJson(403);
        self::assertSame($count, $this->countNodes());

        $placement = $this->request('POST', $uri, Persona::EDITOR, $body);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['AliasBlock', $page->getId(), 'draft'], [$placement['nodeType'], $placement['parent'], $placement['status']]);
        self::assertSame(['en' => 'Block EN', 'fr' => 'Block FR'], $this->titles($placement['id']));
        self::assertSame([$block->getId()], $this->references($placement['id']));
        self::assertSame([$placement['id'], $sibling->getId()], $this->children($page));
        // Purged in each translation.
        self::assertSame([$placement['id'], $placement['id']], $this->purged);

        $french = $this->request('POST', $uri, Persona::EDITOR, ['sharedBlock' => $block->getId(), 'locales' => ['fr'], 'title' => 'Mine', 'nodeType' => 'AliasBlock']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['fr' => 'Mine'], $this->titles($french['id']));
        self::assertSame([$block->getId()], $this->references($french['id']));

        // The parent is only in English: so is its placement.
        $english = $this->request('POST', $this->uri($this->make('Page'), 'placements'), Persona::EDITOR, ['sharedBlock' => $block->getId()]);
        self::assertSame(['en' => 'Block EN'], $this->titles($english['id']));
    }

    public function testPlaceRefusals(): void
    {
        $page = $this->make('Page');
        $block = $this->make('GroupBlock', $page);
        $inside = $this->make('GroupBlock', $block);
        $placement = $this->placed($block, $this->make('Page'));
        $french = $this->make('BasicBlock');
        $this->translated($french, 'fr', 'FR');
        $this->connection()->executeStatement('DELETE ns FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id WHERE ns.node_id = ? AND t.locale = ?', [$french->getId(), 'en']);
        $free = $this->make('BasicBlock');
        $cases = [
            'unknown' => [$page, ['sharedBlock' => 2147483647], 'sharedBlock', null],
            'deleted' => [$page, ['sharedBlock' => $this->make('BasicBlock', status: NodeStatus::DELETED)->getId()], 'sharedBlock', null],
            'itself' => [$block, ['sharedBlock' => $block->getId()], 'sharedBlock', 'shared_block_cycle'],
            'ancestor' => [$inside, ['sharedBlock' => $block->getId()], 'sharedBlock', 'shared_block_cycle'],
            'a placement' => [$page, ['sharedBlock' => $placement->getId()], 'sharedBlock', 'nested_shared_block'],
            'under a shared block' => [$inside, ['sharedBlock' => $free->getId()], 'sharedBlock', 'nested_shared_block'],
            'under a container' => [$this->container(), ['sharedBlock' => $free->getId()], 'sharedBlock', 'nested_shared_block'],
            'type refused by the field' => [$page, ['sharedBlock' => $this->make('Page')->getId()], 'nodeType', 'no_placement_type'],
            'type refused by the parent' => [$this->make('Menu'), ['sharedBlock' => $free->getId()], 'nodeType', 'no_placement_type'],
            'not a placement type' => [$page, ['sharedBlock' => $free->getId(), 'nodeType' => 'GroupBlock'], 'nodeType', 'no_placement_type'],
            'unknown type' => [$page, ['sharedBlock' => $free->getId(), 'nodeType' => 'Unknown'], 'nodeType', 'no_placement_type'],
            'no common translation' => [$page, ['sharedBlock' => $french->getId()], 'locales', 'no_common_translation'],
            'missing translation' => [$page, ['sharedBlock' => $free->getId(), 'locales' => ['en', 'fr']], 'locales', 'no_common_translation'],
            'foreign sibling' => [$page, ['sharedBlock' => $free->getId(), 'placement' => ['position' => 'after', 'sibling' => $free->getId()]], 'placement.sibling', null],
        ];
        $count = $this->countNodes();
        foreach ($cases as $case => [$parent, $body, $path, $code]) {
            foreach (['?dryRun=1', ''] as $query) {
                $this->request('POST', $this->uri($parent, 'placements').$query, Persona::EDITOR, $body);
                $this->assertViolation($path, $code, $case);
            }
        }
        self::assertSame($count, $this->countNodes());
    }

    public function testSeveralPlacementTypes(): void
    {
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $this->container());
        $sharedBlocks = ['Page' => ['field' => 'node_references']];

        $this->request('POST', $this->uri($page, 'placements'), Persona::EDITOR, ['sharedBlock' => $block->getId()], sharedBlocks: $sharedBlocks);
        $this->assertViolation('nodeType', 'ambiguous_placement_type');
        $placement = $this->request('POST', $this->uri($page, 'placements'), Persona::EDITOR, ['sharedBlock' => $block->getId(), 'nodeType' => 'AliasBlock'], sharedBlocks: $sharedBlocks);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('AliasBlock', $placement['nodeType']);
    }

    /**
     * A shared block the user may not read is refused as an unknown one, and hidden placements are not revealed.
     */
    public function testChrootedEditorPlacesPublishedSharedBlocksOnly(): void
    {
        $chroot = $this->chroot();
        $inChroot = $this->make('GroupBlock', $chroot);
        $published = $this->make('BasicBlock', $this->container());
        $draft = $this->make('BasicBlock', $this->container(), NodeStatus::DRAFT);
        $this->placed($inChroot, $this->make('Page'));
        $this->purgeOffspring($chroot);

        $refused = [];
        foreach ([(int) $draft->getId(), 2147483647] as $id) {
            $problem = $this->request('POST', $this->uri($chroot, 'placements'), Persona::EDITOR_CHROOTED, ['sharedBlock' => $id]);
            self::assertProblemJson(422);
            // Without violation code, the type is a hash of the violation object.
            unset($problem['type']);
            $refused[] = $problem;
        }
        self::assertSame($refused[1], $refused[0]);

        $this->request('POST', $this->uri($this->make('Page'), 'placements'), Persona::EDITOR_CHROOTED, ['sharedBlock' => $published->getId()]);
        self::assertProblemJson(404);

        $this->request('POST', $this->uri($chroot, 'placements'), Persona::EDITOR_CHROOTED, ['sharedBlock' => $published->getId()]);
        self::assertResponseStatusCodeSame(201);
        // Shared by a placement outside the chroot only: accepted, as if it were not shared.
        $this->request('POST', $this->uri($inChroot, 'placements'), Persona::EDITOR_CHROOTED, ['sharedBlock' => $published->getId()]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testShareKeepsThePublicPageUnchanged(): void
    {
        $page = $this->translated($this->make('Page'), 'fr', 'Page FR');
        $before = $this->make('BasicBlock', $page);
        $block = $this->translated($this->make('GroupBlock', $page, title: 'Block EN'), 'fr', 'Block FR');
        $child = $this->make('BasicBlock', $block);
        $after = $this->make('BasicBlock', $page);
        $public = $this->publicPage($page);
        $position = $this->connection()->fetchOne('SELECT COUNT(*) FROM nodes WHERE parent_node_id = ?', [$this->container()->getId()]);

        $changes = $this->request('POST', $this->uri($block, 'share').'?dryRun=1', Persona::ADMIN, [])['changes'];
        self::assertSame(['from' => $page->getId(), 'to' => $this->container()->getId()], $changes['nodes/'.$block->getId().'/parent']);
        self::assertSame([$before->getId(), $block->getId(), $after->getId()], $this->children($page));

        $placement = $this->request('POST', $this->uri($block, 'share'), Persona::ADMIN, []);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['AliasBlock', $page->getId(), 'published', $block->isVisible()], [$placement['nodeType'], $placement['parent'], $placement['status'], $placement['visible']]);
        self::assertSame([$before->getId(), $placement['id'], $after->getId()], $this->children($page));
        self::assertSame(['en' => 'Block EN', 'fr' => 'Block FR'], $this->titles($placement['id']));
        self::assertSame([$block->getId()], $this->references($placement['id']));
        self::assertSame($position + 1, \count($this->children($this->container())));
        self::assertContains($block->getId(), $this->children($this->container()));
        self::assertSame([$child->getId()], $this->children($block));
        self::assertSame(2, array_count_values($this->purged)[$placement['id']]);
        self::assertSame(2, array_count_values($this->purged)[$block->getId()]);

        $shared = $this->publicPage($page);
        self::assertCount(3, $shared);
        self::assertSame([$public[0], $public[2]], [$shared[0], $shared[2]]);
        self::assertSame($public[1]['children'], $shared[1]['children']);
        self::assertSame($public[1]['item']['title'], $shared[1]['item']['title']);
        // Only what identifies the placement differs, added by the walker definition of the dev app.
        self::assertSame(['Block EN', $placement['nodeName']], [$shared[1]['metadata']['realTitle'], $shared[1]['metadata']['realSlug']]);
    }

    public function testShareRenamesTheSharedBlockOnly(): void
    {
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $page, NodeStatus::DRAFT, 'Former');

        $placement = $this->request('POST', $this->uri($block, 'share'), Persona::ADMIN, ['title' => 'Shared', 'container' => $this->container()->getId(), 'nodeType' => 'AliasBlock']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('draft', $placement['status']);
        self::assertSame(['en' => 'Former'], $this->titles($placement['id']));
        self::assertSame(['en' => 'Shared'], $this->titles((int) $block->getId()));

        // A title naming no node is kept.
        $punctuation = $this->make('BasicBlock', $page, title: '…');
        $placement = $this->request('POST', $this->uri($punctuation, 'share'), Persona::ADMIN, []);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['en' => '…'], $this->titles($placement['id']));
    }

    public function testShareRefusals(): void
    {
        $page = $this->make('Page');
        $holder = $this->make('GroupBlock', $page);
        $shared = $this->make('GroupBlock', $page);
        $nested = $this->make('BasicBlock', $shared);
        $placement = $this->placed($shared, $holder);
        $locked = $this->make('BasicBlock', $page);
        $locked->setLocked(true);
        $free = $this->make('BasicBlock', $page);
        $this->em()->flush();
        $held = $this->make('BasicBlock', $this->container());

        foreach ([
            'a placement' => [$placement, [], '', 'nested_shared_block'],
            'holds a placement' => [$holder, [], '', 'nested_shared_block'],
            'inside a shared block' => [$nested, [], '', 'nested_shared_block'],
            'in a container' => [$held, [], '', 'nested_shared_block'],
            'locked' => [$locked, [], 'locked', null],
            'deleted' => [$this->make('BasicBlock', $page, NodeStatus::DELETED), [], 'status', 'deleted_node'],
            'type refused by the field' => [$this->make('Page'), [], 'nodeType', 'no_placement_type'],
            'not a container' => [$free, ['container' => $page->getId()], 'container', 'invalid_container'],
            'blank title' => [$free, ['title' => ' '], 'title', null],
        ] as $case => [$block, $body, $path, $code]) {
            foreach (['?dryRun=1', ''] as $query) {
                $count = $this->countNodes();
                $parent = $this->parent($block);
                $this->request('POST', $this->uri($block, 'share').$query, Persona::ADMIN, $body);
                $this->assertViolation($path, $code, $case);
                self::assertSame([$count, $parent], [$this->countNodes(), $this->parent($block)], $case);
            }
        }

        $this->request('POST', $this->uri($free, 'share'), Persona::ADMIN, [], readOnly: true);
        self::assertProblemJson(403);
        $this->request('POST', $this->uri($free, 'share'), Persona::ADMIN, ['container' => 2147483647]);
        self::assertProblemJson(404);

        $second = $this->make('SharedBlocks');
        $this->request('POST', $this->uri($free, 'share'), Persona::ADMIN, []);
        $this->assertViolation('container', 'ambiguous_container');
        $this->request('POST', $this->uri($free, 'share'), Persona::ADMIN, ['container' => $second->getId()]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($second->getId(), $this->parent($free));
    }

    /**
     * @return iterable<string, array{array{field: string, container?: string}}>
     */
    public static function containerlessProvider(): iterable
    {
        yield 'no container declared' => [['field' => 'block']];
        yield 'unknown container type' => [['field' => 'block', 'container' => 'Unknown']];
        yield 'container type without node' => [['field' => 'block', 'container' => 'EMPTY']];
    }

    /**
     * @dataProvider containerlessProvider
     *
     * @param array{field: string, container?: string} $sharedBlock
     */
    public function testShareWithoutContainerIsRefusedAndWritesNothing(array $sharedBlock): void
    {
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $page);
        $count = $this->countNodes();
        if ('EMPTY' === ($sharedBlock['container'] ?? null)) {
            $used = $this->connection()->fetchFirstColumn('SELECT DISTINCT nodetype_name FROM nodes');
            $sharedBlock['container'] = array_values(array_diff(array_map(fn ($nodeType) => $nodeType->getName(), static::getContainer()->get(NodeTypes::class)->all()), $used))[0];
        }

        foreach (['?dryRun=1', ''] as $query) {
            $this->request('POST', $this->uri($block, 'share').$query, Persona::ADMIN, [], sharedBlocks: ['AliasBlock' => $sharedBlock]);
            $this->assertViolation('container', 'no_container');
        }
        self::assertSame([$count, [$block->getId()]], [$this->countNodes(), $this->children($page)]);
    }

    public function testShareRights(): void
    {
        $chroot = $this->chroot();
        $draft = $this->make('BasicBlock', $chroot, NodeStatus::DRAFT);
        $published = $this->make('BasicBlock', $chroot);
        $this->purgeOffspring($chroot);

        $this->request('POST', $this->uri($draft, 'share'), Persona::EDITOR, []);
        self::assertProblemJson(403);

        // May move nodes, not change their status.
        $mover = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_MOVE']);
        $this->request('POST', $this->uri($published, 'share'), $mover, []);
        self::assertProblemJson(403);
        self::assertSame($chroot->getId(), $this->parent($published));

        // The only container is outside the chroot.
        $chrooted = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_MOVE'], $chroot);
        $this->request('POST', $this->uri($draft, 'share'), $chrooted, []);
        self::assertProblemJson(403);
        $this->request('POST', $this->uri($draft, 'share'), $chrooted, ['container' => $this->container()->getId()]);
        self::assertProblemJson(404);

        $container = $this->make('SharedBlocks', $chroot);
        $this->purgeOffspring($chroot);
        $this->request('POST', $this->uri($draft, 'share'), $chrooted, []);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($container->getId(), $this->parent($draft));
    }

    public function testShareKeepsRealms(): void
    {
        $realm = $this->realm(RealmInterface::BEHAVIOUR_NONE);
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $page);
        $other = $this->make('BasicBlock', $page);
        $this->joinRealm($page, $realm);
        self::assertSame(['auto'], $this->realms($block));

        $this->request('POST', $this->uri($block, 'share'), Persona::ADMIN, []);
        $this->assertViolation('container', 'realm_not_inherited');
        self::assertSame($page->getId(), $this->parent($block));

        // The container passes the realm down.
        $private = $this->make('SharedBlocks');
        $this->joinRealm($private, $realm);
        $placement = $this->request('POST', $this->uri($block, 'share'), Persona::ADMIN, ['container' => $private->getId()]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['auto'], $this->realms($block));
        self::assertSame(['auto'], $this->realmsOf($placement['id']));

        // The block holds the realm itself.
        $this->connection()->executeStatement('UPDATE realms_nodes SET inheritance_type = ? WHERE node_id = ?', ['root', $other->getId()]);
        $this->request('POST', $this->uri($other, 'share'), Persona::ADMIN, ['container' => $this->container()->getId()]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['root'], $this->realms($other));
    }

    public function testUnpackReplacesThePlacementByACopy(): void
    {
        $page = $this->make('Page');
        $first = $this->make('BasicBlock', $page);
        $block = $this->translated($this->make('GroupBlock', $this->container(), title: 'Block EN'), 'fr', 'Block FR');
        $child = $this->make('BasicBlock', $block);
        $placement = $this->placed($block, $page);
        $last = $this->make('BasicBlock', $page);
        $placement->setVisible(false);
        $this->em()->flush();

        $changes = $this->request('POST', $this->uri($placement, 'unpack').'?dryRun=1', Persona::ADMIN)['changes'];
        self::assertSame(['nodes/'.$placement->getId().'/status' => ['from' => 'PUBLISHED', 'to' => 'DELETED']], $changes);
        self::assertSame([$first->getId(), $placement->getId(), $last->getId()], $this->children($page));

        $copy = $this->request('POST', $this->uri($placement, 'unpack'), Persona::ADMIN);
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($block->getId(), $copy['id']);
        self::assertSame(['GroupBlock', $page->getId(), 'published', false], [$copy['nodeType'], $copy['parent'], $copy['status'], $copy['visible']]);
        self::assertSame(['en' => 'Block EN', 'fr' => 'Block FR'], $this->titles($copy['id']));
        self::assertSame([$first->getId(), $copy['id'], $last->getId()], $this->children($page));
        self::assertSame(NodeStatus::DELETED->value, $this->status($placement));
        self::assertSame([$this->container()->getId(), [$child->getId()]], [$this->parent($block), $this->children($block)]);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nodes WHERE parent_node_id = ?', [$copy['id']]));
        self::assertSame(2, array_count_values($this->purged)[$copy['id']]);
        self::assertContains($placement->getId(), $this->purged);

        // Unpacking a block that is not published does not publish it.
        $draft = $this->make('BasicBlock', $this->container(), NodeStatus::DRAFT);
        $copy = $this->request('POST', $this->uri($this->placed($draft, $page), 'unpack'), Persona::ADMIN);
        self::assertSame('draft', $copy['status']);
    }

    public function testUnpackRefusals(): void
    {
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $this->container());
        $lockedBlock = $this->make('BasicBlock', $this->container());
        $lockedBlock->setLocked(true);
        $lockedPlacement = $this->placed($block, $page);
        $lockedPlacement->setLocked(true);
        $this->em()->flush();
        $double = $this->placed($block, $page);
        $this->refer($double, $this->make('BasicBlock'), 'block');
        $draft = $this->placed($block, $page, NodeStatus::DRAFT);
        $published = $this->placed($block, $page);

        foreach ([
            'not a placement' => [$block, '', 'not_a_placement'],
            'empty placement' => [$this->make('AliasBlock', $page), '', 'not_a_placement'],
            'several blocks' => [$double, '', 'not_a_placement'],
            'deleted block' => [$this->placed($this->make('BasicBlock', status: NodeStatus::DELETED), $page), '', 'not_a_placement'],
            'locked shared block' => [$this->placed($lockedBlock, $page), 'locked', null],
            'locked placement' => [$lockedPlacement, 'status', null],
        ] as $case => [$node, $path, $code]) {
            $count = $this->countNodes();
            $this->request('POST', $this->uri($node, 'unpack'), Persona::ADMIN);
            $this->assertViolation($path, $code, $case);
            self::assertSame($count, $this->countNodes(), $case);
        }

        $this->request('POST', $this->uri($draft, 'unpack'), Persona::EDITOR);
        self::assertProblemJson(403);
        $this->request('POST', $this->uri($published, 'unpack'), Persona::DELETER);
        self::assertProblemJson(403);
        $this->request('POST', $this->uri($draft, 'unpack'), Persona::DELETER, readOnly: true);
        self::assertProblemJson(403);
        $this->request('POST', $this->uri($draft, 'unpack'), Persona::DELETER);
        self::assertResponseStatusCodeSame(201);

        // A published shared block outside the chroot may be placed, not copied; a draft one is not revealed.
        $chroot = $this->chroot();
        $deleter = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_DELETE', 'ROLE_ACCESS_NODES_STATUS'], $chroot);
        $outside = $this->placed($block, $chroot);
        $hidden = $this->placed($this->make('BasicBlock', $this->container(), NodeStatus::DRAFT), $chroot);
        $this->purgeOffspring($chroot);
        $this->request('POST', $this->uri($outside, 'unpack'), $deleter);
        self::assertProblemJson(403);
        $this->request('POST', $this->uri($hidden, 'unpack'), $deleter);
        $this->assertViolation('', 'not_a_placement');
    }

    /**
     * A block protected by its container only would be public under the page of the placement.
     */
    public function testUnpackKeepsTheRealmOfTheContainer(): void
    {
        $realm = $this->realm();
        $private = $this->make('SharedBlocks');
        $this->joinRealm($private, $realm);
        $page = $this->make('Page');
        $this->make('BasicBlock', $page, title: 'Visible block');
        $block = $this->make('GroupBlock', $private, title: 'Secret block');
        $child = $this->make('BasicBlock', $block);
        $placement = $this->placed($block, $page);
        $atRoot = $this->placed($block, $this->make('Page'));
        $this->connection()->executeStatement('UPDATE nodes SET parent_node_id = NULL WHERE id = ?', [$atRoot->getId()]);
        self::assertSame(['auto', 'auto'], [...$this->realms($block), ...$this->realms($child)]);
        $this->assertNotPublic('Secret block', $page);

        $count = $this->countNodes();
        foreach ([$placement, $atRoot] as $node) {
            foreach (['?dryRun=1', ''] as $query) {
                $this->request('POST', $this->uri($node, 'unpack').$query, Persona::ADMIN);
                $this->assertViolation('', 'realm_not_inherited');
            }
        }
        self::assertSame($count, $this->countNodes());
        $this->assertNotPublic('Secret block', $page);

        // The page passes the realm down to its blocks.
        $privatePage = $this->make('Page');
        $this->joinRealm($privatePage, $realm, RealmInterface::INHERITANCE_NONE);
        $copy = $this->request('POST', $this->uri($this->placed($block, $privatePage), 'unpack'), Persona::ADMIN);
        self::assertResponseStatusCodeSame(201);
        $this->handleRealmMessages();
        self::assertSame(['auto'], $this->realmsOf($copy['id']));
        self::assertSame(['auto'], $this->realmsOf($this->childOf($copy['id'])));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function placementRealmProvider(): iterable
    {
        yield 'root' => [RealmInterface::INHERITANCE_ROOT, false];
        yield 'none' => [RealmInterface::INHERITANCE_NONE, false];
        yield 'root, also inherited by the block' => [RealmInterface::INHERITANCE_ROOT, true];
        yield 'none, also inherited by the block' => [RealmInterface::INHERITANCE_NONE, true];
    }

    /**
     * @dataProvider placementRealmProvider
     */
    public function testUnpackKeepsTheRealmOfThePlacement(string $inheritanceType, bool $inherited): void
    {
        $realm = $this->realm();
        $container = $this->make('SharedBlocks');
        if ($inherited) {
            $this->joinRealm($container, $realm);
        }
        $page = $this->make('Page');
        $this->make('BasicBlock', $page, title: 'Visible block');
        $block = $this->make('GroupBlock', $container, title: 'Secret block');
        $this->make('BasicBlock', $block);
        $placement = $this->placed($block, $page);
        $this->joinRealm($placement, $realm, $inheritanceType);
        $this->assertNotPublic('Secret block', $page);

        $copy = $this->request('POST', $this->uri($placement, 'unpack'), Persona::ADMIN);
        self::assertResponseStatusCodeSame(201);
        // Protected before the workers run, and after.
        foreach ([false, true] as $handle) {
            if ($handle) {
                $this->handleRealmMessages();
            }
            self::assertSame([$inheritanceType], $this->realmsOf($copy['id']));
            self::assertSame(['auto'], $this->realmsOf($this->childOf($copy['id'])));
            if ($handle) {
                $this->assertNotPublic('Secret block', $page);
            }
        }
    }

    public function testSharePassesTheRealmOfTheBlockToThePlacement(): void
    {
        $realm = $this->realm();
        $page = $this->make('Page');
        $this->make('BasicBlock', $page, title: 'Visible block');
        $block = $this->make('GroupBlock', $page, title: 'Secret block');
        $child = $this->make('BasicBlock', $block);
        $this->joinRealm($block, $realm, RealmInterface::INHERITANCE_NONE);
        $this->assertNotPublic('Secret block', $page);

        $placement = $this->request('POST', $this->uri($block, 'share'), Persona::ADMIN, []);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['none'], $this->realmsOf($placement['id']));
        $this->handleRealmMessages();
        self::assertSame(['none', 'none', 'auto'], [...$this->realmsOf($placement['id']), ...$this->realms($block), ...$this->realms($child)]);
        $this->assertNotPublic('Secret block', $page);
    }

    /**
     * @return iterable<string, array{string|null, string|null, list<string>}>
     */
    public static function placedBlockRealmProvider(): iterable
    {
        yield 'block joined as root' => ['root', null, ['root']];
        yield 'block joined as none' => ['none', null, ['none']];
        yield 'inherited from the container' => [null, null, ['none']];
        yield 'inherited from the container and passed down by the page' => [null, 'root', ['auto']];
    }

    /**
     * @dataProvider placedBlockRealmProvider
     *
     * @param string|null  $blockType inheritance type of the block, null when its container holds the realm
     * @param string|null  $pageType  inheritance type of the page in the same realm
     * @param list<string> $expected  inheritance types of the placement
     */
    public function testPlacementIsAsProtectedAsItsBlock(?string $blockType, ?string $pageType, array $expected): void
    {
        $realm = $this->realm();
        $container = $this->make('SharedBlocks');
        $block = $this->make('GroupBlock', $container, title: 'Secret block');
        $this->make('BasicBlock', $block);
        $this->joinRealm(null === $blockType ? $container : $block, $realm, $blockType ?? 'root');
        $page = $this->make('Page');
        if (null !== $pageType) {
            $this->joinRealm($page, $realm, $pageType);
        }

        $placement = $this->request('POST', $this->uri($page, 'placements'), Persona::EDITOR, ['sharedBlock' => $block->getId()]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['en' => 'Secret block'], $this->titles($placement['id']));
        self::assertSame($expected, $this->realmsOf($placement['id']));
        $this->handleRealmMessages();
        self::assertSame($expected, $this->realmsOf($placement['id']));
        $this->request('POST', '/api/admin/nodes/'.$placement['id'].'/publish', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        if (null === $pageType) {
            $this->make('BasicBlock', $page, title: 'Visible block');
            $this->assertNotPublic('Secret block', $page);
        }

        // Its copy, with its descendants, is as protected.
        $copy = $this->request('POST', '/api/admin/nodes/'.$placement['id'].'/unpack', Persona::ADMIN);
        self::assertResponseStatusCodeSame(201);
        $this->handleRealmMessages();
        self::assertSame($expected, $this->realmsOf($copy['id']));
        self::assertSame(['auto'], $this->realmsOf($this->childOf($copy['id'])));
        if (null === $pageType) {
            $this->assertNotPublic('Secret block', $page);
        }
    }

    public function testPlacementOfABlockWithoutRealmIsPublic(): void
    {
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $this->container(), title: 'Open block');

        $placement = $this->request('POST', $this->uri($page, 'placements'), Persona::EDITOR, ['sharedBlock' => $block->getId()]);
        $this->handleRealmMessages();
        self::assertSame([], $this->realmsOf($placement['id']));
        $this->request('POST', '/api/admin/nodes/'.$placement['id'].'/publish', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        $blocks = $this->publicPage($page);
        self::assertCount(1, $blocks);
        self::assertSame('Open block', $blocks[0]['item']['title']);
        self::assertSame($placement['nodeName'], $blocks[0]['metadata']['realSlug']);
    }

    /**
     * A realm the placement holds only for its blocks does not protect the reachable descendants of a copy.
     */
    public function testUnpackRefusesToLoseTheRealmOfAReachableDescendant(): void
    {
        $realm = $this->realm();
        $container = $this->make('SharedBlocks');
        $this->joinRealm($container, $realm);
        $block = $this->make('GroupBlock', $container);
        $this->make('Page', $block);
        $placement = $this->request('POST', $this->uri($this->make('Page'), 'placements'), Persona::ADMIN, ['sharedBlock' => $block->getId()]);
        self::assertSame(['none'], $this->realmsOf($placement['id']));

        $this->request('POST', '/api/admin/nodes/'.$placement['id'].'/unpack', Persona::ADMIN);
        $this->assertViolation('', 'realm_not_inherited');
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function hiddenDatesProvider(): iterable
    {
        yield 'scheduled' => ['+1 day', null];
        yield 'expired' => ['-2 days', '-1 day'];
    }

    /**
     * @dataProvider hiddenDatesProvider
     */
    public function testPlacementHasTheDatesOfItsBlock(string $publishedAt, ?string $unpublishedAt): void
    {
        $page = $this->make('Page');
        $this->make('BasicBlock', $page, title: 'Visible block');
        $block = $this->translated($this->make('BasicBlock', $page, title: 'Secret block'), 'fr', 'Secret FR');
        $this->setDates((int) $block->getId(), $publishedAt, $unpublishedAt);
        $dates = $this->dates((int) $block->getId());
        $this->assertNotPublic('Secret', $page);

        $shared = $this->request('POST', $this->uri($block, 'share'), Persona::ADMIN, []);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($dates, $this->dates($shared['id']));
        $this->assertNotPublic('Secret', $page);

        $placed = $this->request('POST', $this->uri($page, 'placements'), Persona::ADMIN, ['sharedBlock' => $block->getId(), 'locales' => ['en']]);
        self::assertSame(['en' => $dates['en']], $this->dates($placed['id']));
        $this->request('POST', '/api/admin/nodes/'.$placed['id'].'/publish', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        $this->assertNotPublic('Secret', $page);

        // Its own title shows nothing of the block.
        $titled = $this->request('POST', $this->uri($page, 'placements'), Persona::ADMIN, ['sharedBlock' => $block->getId(), 'title' => 'Mine', 'locales' => ['en']]);
        self::assertNotSame(['en' => $dates['en']], $this->dates($titled['id']));
    }

    /**
     * @dataProvider hiddenDatesProvider
     */
    public function testCopyKeepsTheDatesOfThePlacement(string $publishedAt, ?string $unpublishedAt): void
    {
        $page = $this->make('Page');
        $this->make('BasicBlock', $page, title: 'Visible block');
        $block = $this->make('BasicBlock', $this->container(), title: 'Secret block');
        $placement = $this->placed($block, $page);
        $this->setDates((int) $placement->getId(), $publishedAt, $unpublishedAt);
        $this->assertNotPublic('Secret block', $page);

        $copy = $this->request('POST', $this->uri($placement, 'unpack'), Persona::ADMIN);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('published', $copy['status']);
        self::assertSame($this->dates((int) $placement->getId())['en'][1], $this->dates($copy['id'])['en'][1]);
        $this->assertNotPublic('Secret block', $page);
    }

    public function testCopyHasTheNarrowestDates(): void
    {
        $block = $this->make('BasicBlock', $this->container());
        $placement = $this->placed($block, $this->make('Page'));
        $this->setDates((int) $block->getId(), '-3 days', '+5 days');
        $this->setDates((int) $placement->getId(), '-1 day', '+9 days');

        $copy = $this->request('POST', $this->uri($placement, 'unpack'), Persona::ADMIN);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(
            [$this->dates((int) $placement->getId())['en'][0], $this->dates((int) $block->getId())['en'][1]],
            $this->dates($copy['id'])['en'],
        );
    }

    /**
     * The block holds the realm for its blocks only: its reachable descendant inherits it from the page.
     */
    public function testShareKeepsTheRealmOfAReachableDescendant(): void
    {
        $realm = $this->realm();
        $page = $this->make('Page');
        $this->joinRealm($page, $realm);
        $refused = $this->make('GroupBlock', $page);
        $between = $this->make('GroupBlock', $refused);
        $child = $this->make('Page', $between);
        $this->setRealm($refused, 'none');
        self::assertSame(['none', 'auto', 'auto'], [...$this->realms($refused), ...$this->realms($between), ...$this->realms($child)]);

        $this->request('POST', $this->uri($refused, 'share'), Persona::ADMIN, ['container' => $this->container()->getId()]);
        $this->assertViolation('container', 'realm_not_inherited');

        // A node in between passes it down.
        $this->setRealm($between, 'root');
        $this->request('POST', $this->uri($refused, 'share'), Persona::ADMIN, ['container' => $this->container()->getId()]);
        self::assertResponseStatusCodeSame(201);
        $this->handleRealmMessages();
        self::assertSame(['none', 'root', 'auto'], [...$this->realms($refused), ...$this->realms($between), ...$this->realms($child)]);
    }

    /**
     * In a batch, the realm nodes inherited at the former place are not cleaned yet.
     */
    public function testStaleInheritedRealmsAreNotCarried(): void
    {
        $realm = $this->realm();
        $private = $this->make('SharedBlocks');
        $this->joinRealm($private, $realm);
        $page = $this->make('Page');
        $moved = $this->make('GroupBlock', $private, title: 'Moved block');
        $kept = $this->make('GroupBlock', $private, title: 'Secret block');
        $shared = $this->make('GroupBlock', $private);

        $results = $this->request('POST', '/api/admin/batch', Persona::ADMIN, ['operations' => [
            ['method' => 'POST', 'path' => $this->uri($moved, 'move'), 'body' => ['parent' => $this->container()->getId()]],
            ['method' => 'POST', 'path' => $this->uri($page, 'placements'), 'body' => ['sharedBlock' => $moved->getId()]],
            ['method' => 'POST', 'path' => $this->uri($page, 'placements'), 'body' => ['sharedBlock' => $kept->getId()]],
            ['method' => 'POST', 'path' => $this->uri($shared, 'move'), 'body' => ['parent' => $page->getId()]],
            ['method' => 'POST', 'path' => $this->uri($shared, 'share'), 'body' => ['container' => $this->container()->getId()]],
        ]])['results'] ?? [];
        self::assertSame([200, 201, 201, 200, 201], array_column($results, 'status'));
        self::assertSame(['auto'], $this->realms($moved));
        foreach ([1 => [], 2 => ['none'], 4 => []] as $index => $expected) {
            self::assertSame($expected, $this->realmsOf($results[$index]['body']['id']));
        }
        $this->handleRealmMessages();
        self::assertSame([], $this->realms($moved));
        self::assertSame([], $this->realms($shared));
        self::assertSame(['none'], $this->realmsOf($results[2]['body']['id']));
    }

    public function testPlaceABlockHoldingAPlacement(): void
    {
        $chroot = $this->chroot();
        $target = $this->make('BasicBlock', $this->container());
        $published = $this->make('GroupBlock', $this->container());
        $this->placed($target, $this->make('GroupBlock', $published));
        $draft = $this->make('GroupBlock', $this->container());
        $this->placed($target, $draft, NodeStatus::DRAFT);
        $uri = $this->uri($chroot, 'placements');

        foreach ([$published, $draft] as $block) {
            $this->request('POST', $uri, Persona::EDITOR, ['sharedBlock' => $block->getId()]);
            $this->assertViolation('sharedBlock', 'nested_shared_block');
        }
        $this->request('POST', $uri, Persona::EDITOR_CHROOTED, ['sharedBlock' => $published->getId()]);
        $this->assertViolation('sharedBlock', 'nested_shared_block');
        // A draft placement the user may not read is not revealed.
        $this->request('POST', $uri, Persona::EDITOR_CHROOTED, ['sharedBlock' => $draft->getId()]);
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * The first of two concurrent calls is committed after the second one read the node.
     */
    public function testConcurrentCallsAreCheckedAgainUnderLock(): void
    {
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $page);
        $placement = $this->placed($this->make('BasicBlock', $this->container()), $page);
        $containerId = $this->container()->getId();
        $count = $this->countNodes();
        $connection = $this->connection();
        $concurrent = DriverManager::getConnection($connection->getParams(), $connection->getConfiguration());

        try {
            foreach ([
                ['share', $block, 'UPDATE nodes SET parent_node_id = ? WHERE id = ?', $containerId, ''],
                ['unpack', $placement, 'UPDATE nodes SET status = ? WHERE id = ?', NodeStatus::DELETED->value, 'status'],
            ] as [$method, $node, $sql, $value, $path]) {
                $node = $this->managed($node);
                self::assertInstanceOf(Node::class, $node);
                $concurrent->executeStatement($sql, [$value, $node->getId()]);
                try {
                    static::getContainer()->get(SharedBlockManager::class)->{$method}(Actor::system(), $node);
                    self::fail('The second call must be refused.');
                } catch (ValidationFailedException $exception) {
                    self::assertSame($path, $exception->getViolations()->get(0)->getPropertyPath());
                }
                static::getContainer()->get('doctrine')->resetManager();
            }

            // The same after the snapshot of the transaction, as in a batch: refused by the check or by the database
            // (MariaDB innodb_snapshot_isolation).
            $free = $this->managed($this->make('BasicBlock', $page));
            self::assertInstanceOf(Node::class, $free);
            try {
                static::getContainer()->get(TransactionRunner::class)->run(function () use ($concurrent, $containerId, $free): void {
                    $this->countNodes(); // Takes the snapshot.
                    $concurrent->executeStatement('UPDATE nodes SET parent_node_id = ? WHERE id = ?', [$containerId, $free->getId()]);
                    static::getContainer()->get(SharedBlockManager::class)->share(Actor::system(), $free);
                });
                self::fail('The second call must be refused.');
            } catch (DriverException|ValidationFailedException) {
            }
            // MariaDB rolled the whole transaction back: DBAL still counts its savepoints.
            $this->connection()->close();
            static::getContainer()->get('doctrine')->resetManager();

            // The second call waits for the first one.
            $free = $this->managed($this->make('BasicBlock', $page));
            self::assertInstanceOf(Node::class, $free);
            $concurrent->beginTransaction();
            $concurrent->executeQuery('SELECT id FROM nodes WHERE id = ? FOR UPDATE', [$free->getId()]);
            $this->connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                static::getContainer()->get(SharedBlockManager::class)->share(Actor::system(), $free);
                self::fail('The second call must wait.');
            } catch (LockWaitTimeoutException) {
            } finally {
                $concurrent->rollBack();
                $this->connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            }
        } finally {
            $concurrent->close();
            static::getContainer()->get('doctrine')->resetManager();
        }
        self::assertSame($count + 2, $this->countNodes());
    }

    /**
     * Reading the node again keeps the changes of the previous operations of the batch.
     */
    public function testBatchChangesAreKeptWhenSharing(): void
    {
        $page = $this->make('Page');
        $block = $this->make('GroupBlock', $page);
        $child = $this->make('BasicBlock', $page);
        $node = '/api/admin/nodes/'.$block->getId();

        $results = $this->request('POST', '/api/admin/batch', Persona::ADMIN, ['operations' => [
            ['method' => 'PATCH', 'path' => $node.'/sources/en', 'body' => ['title' => 'Patched']],
            ['method' => 'PATCH', 'path' => $node, 'body' => ['visible' => false]],
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$child->getId().'/move', 'body' => ['parent' => $block->getId()]],
            ['method' => 'POST', 'path' => $node.'/share', 'body' => new \stdClass()],
            ['method' => 'POST', 'path' => '/api/admin/nodes/{{3.id}}/unpack'],
        ]])['results'] ?? [];
        self::assertSame([200, 200, 200, 201, 201], array_column($results, 'status'));
        self::assertSame(['en' => 'Patched'], $this->titles((int) $block->getId()));
        $copy = $results[4]['body'];
        self::assertSame(['en' => 'Patched'], $this->titles($copy['id']));
        self::assertFalse($copy['visible']);
        self::assertSame([$child->getId()], $this->children($block));
        self::assertGreaterThan(0, $this->childOf($copy['id']));
    }

    public function testDeleteWithPlacements(): void
    {
        $page = $this->make('Page');
        $block = $this->make('GroupBlock', $this->container());
        $child = $this->make('BasicBlock', $block);
        $first = $this->placed($block, $page);
        $draft = $this->placed($block, $page, NodeStatus::DRAFT);
        $linked = $this->make('Page');
        $this->refer($linked, $block, 'node_references');
        $uri = '/api/admin/nodes/'.$block->getId().'?placements=1';

        $changes = $this->request('DELETE', $uri.'&dryRun=1', Persona::DELETER, readOnly: true)['changes'];
        self::assertEqualsCanonicalizing([
            'nodes/'.$block->getId().'/status' => ['from' => 'PUBLISHED', 'to' => 'DELETED'],
            'nodes/'.$child->getId().'/status' => ['from' => 'PUBLISHED', 'to' => 'DELETED'],
            'nodes/'.$first->getId().'/status' => ['from' => 'PUBLISHED', 'to' => 'DELETED'],
            'nodes/'.$draft->getId().'/status' => ['from' => 'DRAFT', 'to' => 'DELETED'],
        ], $changes);
        $this->request('DELETE', $uri, Persona::DELETER, readOnly: true);
        self::assertProblemJson(403);
        $this->request('DELETE', $uri, Persona::EDITOR);
        self::assertProblemJson(403);

        // A locked placement refuses the whole.
        $this->connection()->executeStatement('UPDATE nodes SET locked = 1 WHERE id = ?', [$draft->getId()]);
        $this->request('DELETE', $uri, Persona::DELETER);
        $this->assertViolation('placements['.$draft->getId().'].status', null);
        self::assertSame(NodeStatus::PUBLISHED->value, $this->status($block));
        $this->connection()->executeStatement('UPDATE nodes SET locked = 0 WHERE id = ?', [$draft->getId()]);

        $this->request('DELETE', $uri, Persona::DELETER);
        self::assertResponseStatusCodeSame(204);
        foreach ([$block, $child, $first, $draft] as $node) {
            self::assertSame(NodeStatus::DELETED->value, $this->status($node));
            self::assertContains($node->getId(), $this->purged);
        }
        self::assertSame(NodeStatus::PUBLISHED->value, $this->status($linked));
    }

    public function testDeleteWithoutPlacementsParameterKeepsThem(): void
    {
        $block = $this->make('BasicBlock', $this->container());
        $placement = $this->placed($block, $this->make('Page'));

        $this->request('DELETE', '/api/admin/nodes/'.$block->getId(), Persona::DELETER);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([NodeStatus::DELETED->value, NodeStatus::PUBLISHED->value], [$this->status($block), $this->status($placement)]);
    }

    /**
     * A placement outside the chroot refuses the whole, without telling which one nor how many.
     */
    public function testDeleteWithPlacementsOutsideTheChroot(): void
    {
        $chroot = $this->chroot();
        $block = $this->make('BasicBlock', $chroot);
        $inside = $this->placed($block, $chroot);
        $outside = $this->placed($block, $this->make('Page'));
        $this->purgeOffspring($chroot);
        $deleter = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_DELETE'], $chroot);

        foreach (['', '&dryRun=1'] as $query) {
            $this->request('DELETE', '/api/admin/nodes/'.$block->getId().'?placements=1'.$query, $deleter);
            $problem = self::assertProblemJson(403);
            self::assertStringNotContainsString((string) $outside->getId(), json_encode($problem, \JSON_THROW_ON_ERROR));
        }
        self::assertSame([NodeStatus::PUBLISHED->value, NodeStatus::PUBLISHED->value], [$this->status($block), $this->status($inside)]);
    }

    /**
     * Retargeting a placement: never to one of its ancestors, and every translation is updated.
     */
    public function testRetargetGuardAndEvents(): void
    {
        $block = $this->make('GroupBlock');
        $nested = $this->make('GroupBlock', $block);
        $other = $this->translated($this->make('BasicBlock'), 'fr', 'FR');
        $placement = $this->translated($this->placed($other, $nested), 'fr', 'FR');
        $another = $this->make('BasicBlock');
        $uri = '/api/admin/nodes/'.$placement->getId().'/sources/en';

        foreach ([$block, $nested] as $ancestor) {
            $this->request('PATCH', $uri, Persona::EDITOR, ['fields' => ['block' => [$ancestor->getId()]]]);
            self::assertStringContainsString('inside itself', (string) json_encode(self::assertProblemJson(422)));
        }
        self::assertSame([$other->getId()], $this->references((int) $placement->getId()));

        $this->request('PATCH', $uri, Persona::EDITOR, ['fields' => ['block' => [$another->getId()]]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$another->getId()], $this->references((int) $placement->getId()));
        self::assertSame([$placement->getId(), $placement->getId()], $this->purged);
    }

    public function testBatchAndIfMatch(): void
    {
        $page = $this->make('Page');
        $block = $this->make('BasicBlock', $page);
        $count = $this->countNodes();
        $operations = [
            ['method' => 'POST', 'path' => $this->uri($block, 'share')],
            ['method' => 'POST', 'path' => $this->uri($page, 'placements'), 'body' => ['sharedBlock' => $block->getId()]],
            ['method' => 'POST', 'path' => '/api/admin/nodes/{{1.id}}/publish'],
            ['method' => 'POST', 'path' => '/api/admin/nodes/{{0.id}}/unpack'],
        ];
        $operations[0]['body'] = new \stdClass();

        // The last operation fails: nothing is written.
        $this->request('POST', '/api/admin/batch', Persona::ADMIN, ['operations' => [...$operations, ['method' => 'POST', 'path' => $this->uri($page, 'unpack')]]]);
        self::assertProblemJson(422);
        self::assertSame([$count, [$block->getId()], []], [$this->countNodes(), $this->children($page), $this->purged]);

        $results = $this->request('POST', '/api/admin/batch', Persona::ADMIN, ['operations' => $operations])['results'];
        self::assertSame([201, 201, 200, 201], array_column($results, 'status'));
        self::assertSame($this->container()->getId(), $this->parent($block));

        $uri = $this->uri($page, 'placements');
        $this->request('POST', $uri, Persona::ADMIN, ['sharedBlock' => $block->getId()], ifMatch: '"stale"');
        self::assertProblemJson(412);
        $client = self::createClient();
        $etag = $client->request('GET', '/api/admin/nodes/'.$page->getId(), ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'], 'headers' => ['Accept' => 'application/json']])->getHeaders()['etag'][0];
        $this->request('POST', $uri, Persona::ADMIN, ['sharedBlock' => $block->getId()], ifMatch: $etag);
        self::assertResponseStatusCodeSame(201);
    }

    private function make(string $nodeType, ?Node $parent = null, NodeStatus $status = NodeStatus::PUBLISHED, ?string $title = null): Node
    {
        return $this->node($nodeType, $parent, $status, $title)->getNode();
    }

    private function placed(Node $block, Node $parent, NodeStatus $status = NodeStatus::PUBLISHED): Node
    {
        return $this->place($block, $parent, $status)->getNode();
    }

    private function translated(Node $node, string $locale, string $title): Node
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(Translation::class, $translation);
        $base = $node->getNodeSources()->first();
        self::assertInstanceOf(NodesSources::class, $base);
        static::getContainer()->get(NodeTranslator::class)->createSource($base, $translation)->setTitle($title);
        $this->em()->flush();

        return $node;
    }

    private function container(): Node
    {
        $container = $this->em()->getRepository(Node::class)->findOneBy(['nodeTypeName' => 'SharedBlocks'], ['id' => 'ASC']);
        self::assertInstanceOf(Node::class, $container);

        return $container;
    }

    private function chroot(): Node
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);

        return $chroot;
    }

    /**
     * The nodes are written without the events purging this cache.
     */
    private function purgeOffspring(Node $node): void
    {
        static::getContainer()->get(CachedNodeOffspringResolverInterface::class)->purgeOffspringCache($node);
    }

    private function uri(Node $node, string $operation): string
    {
        return '/api/admin/nodes/'.$node->getId().'/'.$operation;
    }

    /**
     * @param Persona|string                                          $actor        a persona, or a personal token secret
     * @param array<string, mixed>                                    $body
     * @param array<string, array{field: string, container?: string}> $sharedBlocks declarations to use instead, by node-type name
     *
     * @return array<string, mixed> empty for a 204
     */
    private function request(string $method, string $uri, Persona|string $actor, array $body = [], bool $readOnly = false, array $sharedBlocks = [], ?string $ifMatch = null): array
    {
        $token = $actor instanceof Persona ? self::personaApiToken($actor, $readOnly)['secret'] : $actor;
        $client = self::createClient();
        $client->disableReboot();
        $container = $client->getContainer()->get('test.service_container');
        if ([] !== $sharedBlocks) {
            foreach ($sharedBlocks as $nodeType => $sharedBlock) {
                $container->get(NodeTypes::class)->get($nodeType)?->setSharedBlock($sharedBlock);
            }
            $container->get(DecoratedNodeTypes::class)->reset();
        }
        $this->purged = [];
        $dispatcher = $container->get('event_dispatcher');
        $dispatcher->addListener(NodesSourcesUpdatedEvent::class, function (NodesSourcesUpdatedEvent $event): void {
            $this->purged[] = (int) $event->getNodeSource()->getNode()->getId();
        });
        $dispatcher->addListener('workflow.node.completed', function (CompletedEvent $event): void {
            $node = $event->getSubject();
            self::assertInstanceOf(Node::class, $node);
            $this->purged[] = (int) $node->getId();
        });
        $response = $client->request($method, $uri, [
            'auth_bearer' => $token,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json',
                ...(null !== $ifMatch ? ['If-Match' => $ifMatch] : []),
            ],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ]);
        if ($response->getStatusCode() >= 400) {
            $this->purged = [];
        }

        return 204 === $response->getStatusCode() ? [] : $response->toArray(false);
    }

    private function assertViolation(string $path, ?string $code, string $message = ''): void
    {
        self::assertResponseStatusCodeSame(422, $message);
        $problem = self::assertProblemJson(422);
        self::assertCount(1, $problem['violations'] ?? [], $message.json_encode($problem));
        self::assertSame($path, $problem['violations'][0]['propertyPath'], $message);
        if (null !== $code) {
            self::assertSame($code, $problem['violations'][0]['code'] ?? null, $message);
        }
    }

    private function realm(string $behaviour = RealmInterface::BEHAVIOUR_DENY): Realm
    {
        $realm = (new Realm())->setName('Shared block realm '.uniqid())->setType(RealmInterface::TYPE_ROLE)->setRole('ROLE_SHARED_BLOCK_TEST')->setBehaviour($behaviour);
        $this->em()->persist($realm);
        $this->em()->flush();
        $this->entities[] = [Realm::class, (int) $realm->getId()];

        return $realm;
    }

    /**
     * Handles the realm inheritance messages sent by the last request, and the ones they send, as the workers do.
     */
    private function handleRealmMessages(): void
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->em()->clear();
        $handled = 0;
        while ([] !== $envelopes = [...$transport->get()]) {
            foreach ($envelopes as $envelope) {
                $transport->ack($envelope);
                if (str_contains($envelope->getMessage()::class, 'RealmNodeInheritance')) {
                    static::getContainer()->get('messenger.bus.default')->dispatch($envelope->with(new ReceivedStamp('async')));
                    ++$handled;
                }
            }
        }
        self::assertGreaterThan(0, $handled);
        $this->em()->clear();
    }

    private function assertNotPublic(string $title, Node $page): void
    {
        $blocks = json_encode($this->publicPage($page), \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Visible block', $blocks);
        self::assertStringNotContainsString($title, $blocks);
    }

    private function joinRealm(Node $node, Realm $realm, string $inheritanceType = RealmInterface::INHERITANCE_ROOT): void
    {
        $this->em()->persist((new RealmNode())->setNode($this->managed($node) ?? $node)->setRealm($this->em()->find(Realm::class, $realm->getId()) ?? $realm)->setInheritanceType($inheritanceType));
        $this->em()->flush();
    }

    /**
     * @return list<string> inheritance types
     */
    private function realms(Node $node): array
    {
        return $this->realmsOf((int) $node->getId());
    }

    /**
     * @return list<string> inheritance types
     */
    private function realmsOf(int $node): array
    {
        return $this->connection()->fetchFirstColumn('SELECT inheritance_type FROM realms_nodes WHERE node_id = ?', [$node]);
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles, ?Node $chroot = null): string
    {
        $user = new User();
        $user->setUsername('shared-blocks-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot($this->managed($chroot));
        $this->em()->persist($user);
        $this->em()->flush();
        $this->entities[] = [User::class, (int) $user->getId()];

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'shared blocks test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    /**
     * @return array<string, string> titles by locale, sorted by locale
     */
    private function titles(int $node): array
    {
        return $this->connection()->fetchAllKeyValue('SELECT t.locale, ns.title FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id WHERE ns.node_id = ? ORDER BY t.locale', [$node]);
    }

    /**
     * @return list<int>
     */
    private function references(int $node): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT node_b_id FROM nodes_to_nodes WHERE node_a_id = ? AND field_name = ?', [$node, 'block']));
    }

    /**
     * @return list<int> ids of the children not deleted, by position
     */
    private function children(Node $parent): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM nodes WHERE parent_node_id = ? AND status <> ? ORDER BY position', [$parent->getId(), NodeStatus::DELETED->value]));
    }

    private function setRealm(Node $node, string $inheritanceType): void
    {
        $this->connection()->executeStatement('UPDATE realms_nodes SET inheritance_type = ? WHERE node_id = ?', [$inheritanceType, $node->getId()]);
    }

    private function setDates(int $node, string $publishedAt, ?string $unpublishedAt): void
    {
        $this->connection()->executeStatement('UPDATE nodes_sources SET published_at = ?, unpublished_at = ? WHERE node_id = ?', [
            (new \DateTime($publishedAt))->format('Y-m-d H:i:s'),
            null !== $unpublishedAt ? (new \DateTime($unpublishedAt))->format('Y-m-d H:i:s') : null,
            $node,
        ]);
        $this->em()->clear();
    }

    /**
     * @return array<string, array{string|null, string|null}> publication dates by locale
     */
    private function dates(int $node): array
    {
        $dates = [];
        foreach ($this->connection()->fetchAllNumeric('SELECT t.locale, ns.published_at, ns.unpublished_at FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id WHERE ns.node_id = ? ORDER BY t.locale', [$node]) as [$locale, $published, $unpublished]) {
            $dates[$locale] = [$published, $unpublished];
        }

        return $dates;
    }

    private function childOf(int $node): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE parent_node_id = ?', [$node]);
    }

    private function parent(Node $node): ?int
    {
        $parent = $this->connection()->fetchOne('SELECT parent_node_id FROM nodes WHERE id = ?', [$node->getId()]);

        return null === $parent ? null : (int) $parent;
    }

    private function status(Node $node): int
    {
        return (int) $this->connection()->fetchOne('SELECT status FROM nodes WHERE id = ?', [$node->getId()]);
    }

    private function countNodes(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nodes');
    }

    /**
     * @return list<array<string, mixed>> blocks of the public page
     */
    private function publicPage(Node $page): array
    {
        static::getContainer()->get('cache.app')->clear();
        $path = static::getContainer()->get(UrlGeneratorInterface::class)->generate(
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
            [RouteObjectInterface::ROUTE_OBJECT => $this->managed($page)?->getNodeSources()->first()],
        );
        $response = self::createClient()->request('GET', '/api/web_response_by_path', ['query' => ['path' => $path]]);
        self::assertResponseIsSuccessful();

        return $response->toArray()['blocks'];
    }
}
