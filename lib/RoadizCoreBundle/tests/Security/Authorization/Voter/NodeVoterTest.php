<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Strategy\AccessDecisionStrategyInterface;
use Symfony\Component\Security\Core\Authorization\Strategy\AffirmativeStrategy;
use Symfony\Component\Security\Core\Authorization\Strategy\UnanimousStrategy;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

/**
 * NodeVoter delegates all chroot/ancestor-walk logic to the injected
 * NodeChrootResolver + NodeOffspringResolverInterface services (it never
 * walks getParent() itself), so those are mocked directly to simulate
 * "node is/isn't inside user chroot" instead of building a real parent chain.
 */
final class NodeVoterTest extends TestCase
{
    private function createVoter(
        ?NodeChrootResolver $chrootResolver = null,
        ?NodeOffspringResolverInterface $offspringResolver = null,
        ?AccessDecisionManagerInterface $accessDecisionManager = null,
    ): NodeVoter {
        return new NodeVoter(
            $chrootResolver ?? $this->createChrootResolver(null),
            $offspringResolver ?? $this->createMock(NodeOffspringResolverInterface::class),
            $accessDecisionManager ?? $this->createMock(AccessDecisionManagerInterface::class),
        );
    }

    private function createChrootResolver(?Node $chroot): NodeChrootResolver
    {
        $resolver = $this->createMock(NodeChrootResolver::class);
        $resolver->method('getChroot')->willReturn($chroot);

        return $resolver;
    }

    /**
     * @param array<int> $offspringIds
     */
    private function createOffspringResolver(array $offspringIds): NodeOffspringResolverInterface
    {
        $resolver = $this->createMock(NodeOffspringResolverInterface::class);
        $resolver->method('getAllOffspringIds')->willReturn($offspringIds);

        return $resolver;
    }

    private function createAccessDecisionManager(bool $granted): AccessDecisionManagerInterface
    {
        $manager = $this->createMock(AccessDecisionManagerInterface::class);
        $manager->method('decide')->willReturn($granted);

        return $manager;
    }

    private function createToken(): TokenInterface
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn(null);

        return $token;
    }

    private function createNode(int $id): Node
    {
        $node = $this->createMock(Node::class);
        $node->method('getId')->willReturn($id);

        return $node;
    }

    private function createNodesSources(Node $node): NodesSources
    {
        $nodesSources = $this->createMock(NodesSources::class);
        $nodesSources->method('getNode')->willReturn($node);

        return $nodesSources;
    }

    /*
     * --- CREATE ---
     */

    public function testCreateGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::CREATE]),
        );
    }

    public function testCreateDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::CREATE]),
        );
    }

    /*
     * --- DUPLICATE ---
     */

    public function testDuplicateGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::DUPLICATE]),
        );
    }

    public function testDuplicateDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::DUPLICATE]),
        );
    }

    /*
     * --- CREATE_AT_ROOT ---
     */

    public function testCreateAtRootGrantedWhenRoleGrantedAndNoChroot(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), null, [NodeVoter::CREATE_AT_ROOT]),
        );
    }

    public function testCreateAtRootDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), null, [NodeVoter::CREATE_AT_ROOT]),
        );
    }

    /*
     * --- SEARCH (chroot-agnostic: all node users can search even if chroot-ed) ---
     */

    public function testSearchGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), null, [NodeVoter::SEARCH]),
        );
    }

    public function testSearchDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), null, [NodeVoter::SEARCH]),
        );
    }

    /*
     * --- READ ---
     */

    public function testReadGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::READ]),
        );
    }

    public function testReadDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::READ]),
        );
    }

    public function testReadGrantedWithNodesSourcesSubjectUnwrapsToNode(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));
        $nodesSources = $this->createNodesSources($this->createNode(1));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $nodesSources, [NodeVoter::READ]),
        );
    }

    /*
     * --- READ_AT_ROOT (same rules as canCreateAtRoot, own reasons) ---
     */

    public function testAtRootDeniedWithChrootGivesActionReason(): void
    {
        $voter = $this->createVoter(
            chrootResolver: $this->createChrootResolver($this->createNode(1)),
            accessDecisionManager: $this->createAccessDecisionManager(true),
        );

        foreach ([NodeVoter::READ_AT_ROOT => 'read', NodeVoter::CREATE_AT_ROOT => 'create'] as $attribute => $action) {
            $vote = new Vote();
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->createToken(), null, [$attribute], $vote));
            self::assertSame([\sprintf('User has a chroot, cannot %s nodes at root.', $action)], $vote->reasons);
        }
    }

    public function testReadAtRootGrantedWhenRoleGrantedAndNoChroot(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), null, [NodeVoter::READ_AT_ROOT]),
        );
    }

    public function testReadAtRootDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), null, [NodeVoter::READ_AT_ROOT]),
        );
    }

    /*
     * --- READ_LOGS (at least one of ROLE_ACCESS_NODES / ROLE_ACCESS_LOGS) ---
     */

    public function testReadLogsGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::READ_LOGS]),
        );
    }

    public function testReadLogsDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::READ_LOGS]),
        );
    }

    /*
     * --- EDIT_CONTENT ---
     */

    public function testEditContentGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_CONTENT]),
        );
    }

    public function testEditContentDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_CONTENT]),
        );
    }

    /*
     * --- EDIT_TAGS (at least one of ROLE_ACCESS_NODES / ROLE_ACCESS_TAGS) ---
     */

    public function testEditTagsGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_TAGS]),
        );
    }

    public function testEditTagsDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_TAGS]),
        );
    }

    /*
     * --- EDIT_REALMS ---
     */

    public function testEditRealmsGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_REALMS]),
        );
    }

    public function testEditRealmsDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_REALMS]),
        );
    }

    /*
     * --- EDIT_SETTING ---
     */

    public function testEditSettingGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_SETTING]),
        );
    }

    public function testEditSettingDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_SETTING]),
        );
    }

    /*
     * --- EDIT_STATUS ---
     */

    public function testEditStatusGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_STATUS]),
        );
    }

    public function testEditStatusDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_STATUS]),
        );
    }

    /*
     * --- EDIT_ATTRIBUTE ---
     */

    public function testEditAttributeGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_ATTRIBUTE]),
        );
    }

    public function testEditAttributeDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::EDIT_ATTRIBUTE]),
        );
    }

    /*
     * --- DELETE ---
     */

    public function testDeleteGrantedWhenRoleGranted(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::DELETE]),
        );
    }

    public function testDeleteDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $this->createNode(1), [NodeVoter::DELETE]),
        );
    }

    /*
     * --- EMPTY_TRASH ---
     */

    public function testEmptyTrashGrantedWhenRoleGrantedAndNoChroot(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(true));

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), null, [NodeVoter::EMPTY_TRASH]),
        );
    }

    public function testEmptyTrashDeniedWhenRoleMissing(): void
    {
        $voter = $this->createVoter(accessDecisionManager: $this->createAccessDecisionManager(false));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), null, [NodeVoter::EMPTY_TRASH]),
        );
    }

    /*
     * --- Chroot inheritance: a user chroot-ed to node A can act on a
     * descendant of A, but not on a sibling subtree outside A's descendants.
     */

    public function testChrootedUserGrantedOnDescendantNode(): void
    {
        $chroot = $this->createNode(10);
        $descendant = $this->createNode(20);

        $voter = $this->createVoter(
            chrootResolver: $this->createChrootResolver($chroot),
            offspringResolver: $this->createOffspringResolver([11, 20, 21]),
            accessDecisionManager: $this->createAccessDecisionManager(true),
        );

        foreach ([NodeVoter::EDIT_CONTENT, NodeVoter::EDIT_BASE_CONTENT, NodeVoter::TRANSLATE] as $attribute) {
            self::assertSame(
                VoterInterface::ACCESS_GRANTED,
                $voter->vote($this->createToken(), $descendant, [$attribute]),
                $attribute,
            );
        }
    }

    public function testChrootedUserDeniedOnSiblingSubtreeOutsideChroot(): void
    {
        $chroot = $this->createNode(10);
        $sibling = $this->createNode(99);

        $voter = $this->createVoter(
            chrootResolver: $this->createChrootResolver($chroot),
            offspringResolver: $this->createOffspringResolver([11, 20, 21]),
            accessDecisionManager: $this->createAccessDecisionManager(true),
        );

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($this->createToken(), $sibling, [NodeVoter::EDIT_CONTENT]),
        );
    }

    public function testChrootedUserDeniedOnChrootNodeItselfWhenActionExcludesChroot(): void
    {
        $chroot = $this->createNode(10);

        $voter = $this->createVoter(
            chrootResolver: $this->createChrootResolver($chroot),
            offspringResolver: $this->createOffspringResolver([]),
            accessDecisionManager: $this->createAccessDecisionManager(true),
        );

        // These attributes do not include the chroot node itself.
        foreach ([NodeVoter::EDIT_SETTING, NodeVoter::EDIT_BASE_CONTENT, NodeVoter::TRANSLATE, NodeVoter::READ_LOGS, NodeVoter::DUPLICATE] as $attribute) {
            self::assertSame(
                VoterInterface::ACCESS_DENIED,
                $voter->vote($this->createToken(), $this->createNode(10), [$attribute]),
                $attribute,
            );
        }
    }

    public function testChrootedUserGrantedOnChrootNodeItselfWhenActionIncludesChroot(): void
    {
        $chroot = $this->createNode(10);

        $voter = $this->createVoter(
            chrootResolver: $this->createChrootResolver($chroot),
            offspringResolver: $this->createOffspringResolver([]),
            accessDecisionManager: $this->createAccessDecisionManager(true),
        );

        // READ and EDIT_CONTENT include the chroot node itself.
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(10), [NodeVoter::READ]),
        );
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($this->createToken(), $this->createNode(10), [NodeVoter::EDIT_CONTENT]),
        );
    }

    /*
     * --- Workflow and node setting attributes, with the real Core role hierarchy ---
     */

    private const array WORKFLOW_ATTRIBUTES = [
        NodeVoter::EDIT_CONTENT,
        NodeVoter::EDIT_BASE_CONTENT,
        NodeVoter::EDIT_SETTING,
        NodeVoter::EDIT_STATUS,
        NodeVoter::DELETE,
        NodeVoter::PUBLISH,
        NodeVoter::UNPUBLISH,
        NodeVoter::ARCHIVE,
        NodeVoter::UNDELETE,
        NodeVoter::MOVE,
        NodeVoter::EDIT_HOME,
        NodeVoter::TRANSTYPE,
        NodeVoter::TRANSLATE,
    ];

    /**
     * The access decision manager also votes with the voter under test, then with the project voter, as in the application.
     *
     * @param list<string> $roles
     */
    private function voteWithRoles(
        array $roles,
        string $attribute,
        Node $node,
        ?Node $chroot = null,
        array $offspringIds = [],
        ?AccessDecisionStrategyInterface $strategy = null,
        ?VoterInterface $projectVoter = null,
    ): int {
        /** @var array<string, list<string>> $hierarchy */
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voters = new \ArrayObject(array_filter([new RoleHierarchyVoter(new RoleHierarchy($hierarchy)), $projectVoter]));
        $voter = $this->createVoter(
            chrootResolver: $this->createChrootResolver($chroot),
            offspringResolver: $this->createOffspringResolver($offspringIds),
            accessDecisionManager: new AccessDecisionManager($voters, $strategy),
        );
        $voters->append($voter);
        $roles = ['ROLE_BACKEND_USER', ...$roles];

        return $voter->vote(new UsernamePasswordToken(new InMemoryUser('test', null, $roles), 'main', $roles), $node, [$attribute]);
    }

    /**
     * Same roles as the back-office: status changes need the nodes role (workflow guard) and the status role,
     * restoring needs the nodes role and the delete role, transtyping and the home node need the node setting
     * role, moving needs the node setting or the node move role, translating needs the nodes role.
     *
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function workflowRoleMatrixProvider(): iterable
    {
        $content = [NodeVoter::EDIT_CONTENT, NodeVoter::EDIT_BASE_CONTENT, NodeVoter::TRANSLATE];
        $status = [NodeVoter::PUBLISH, NodeVoter::UNPUBLISH, NodeVoter::ARCHIVE];
        $setting = [NodeVoter::EDIT_SETTING, NodeVoter::MOVE, NodeVoter::EDIT_HOME, NodeVoter::TRANSTYPE];

        yield 'backend user only' => [[], []];
        yield 'nodes' => [['ROLE_ACCESS_NODES'], $content];
        yield 'status only' => [['ROLE_ACCESS_NODES_STATUS'], [NodeVoter::EDIT_STATUS]];
        yield 'nodes + status' => [['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'], [...$content, NodeVoter::EDIT_STATUS, ...$status]];
        yield 'delete only' => [['ROLE_ACCESS_NODES_DELETE'], [NodeVoter::DELETE]];
        yield 'nodes + delete' => [['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_DELETE'], [...$content, NodeVoter::DELETE, NodeVoter::UNDELETE]];
        yield 'setting only' => [['ROLE_ACCESS_NODES_SETTING'], $setting];
        yield 'move only' => [['ROLE_ACCESS_NODES_MOVE'], [NodeVoter::MOVE]];
        yield 'nodes + move' => [['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_MOVE'], [...$content, NodeVoter::MOVE]];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::WORKFLOW_ATTRIBUTES];
    }

    /**
     * @dataProvider workflowRoleMatrixProvider
     *
     * @param list<string> $roles
     * @param list<string> $granted
     */
    public function testWorkflowRoleMatrix(array $roles, array $granted): void
    {
        foreach (self::WORKFLOW_ATTRIBUTES as $attribute) {
            self::assertSame(
                \in_array($attribute, $granted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->voteWithRoles($roles, $attribute, $this->createNode(1)),
                $attribute
            );
        }
    }

    /**
     * On its chroot, a chrooted user only edits content: composite attributes stay denied.
     */
    public function testChrootedUserGetsWorkflowAttributesInsideChrootButNotOnIt(): void
    {
        $chroot = $this->createNode(10);
        $insideChroot = array_diff(self::WORKFLOW_ATTRIBUTES, [NodeVoter::EDIT_HOME]);

        foreach (self::WORKFLOW_ATTRIBUTES as $attribute) {
            self::assertSame(
                \in_array($attribute, $insideChroot, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->voteWithRoles(['ROLE_SUPERADMIN'], $attribute, $this->createNode(20), $chroot, [20]),
                $attribute.' inside chroot'
            );
            self::assertSame(
                NodeVoter::EDIT_CONTENT === $attribute ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->voteWithRoles(['ROLE_SUPERADMIN'], $attribute, $this->createNode(10), $chroot, [20]),
                $attribute.' on chroot'
            );
            self::assertSame(
                VoterInterface::ACCESS_DENIED,
                $this->voteWithRoles(['ROLE_SUPERADMIN'], $attribute, $this->createNode(99), $chroot, [20]),
                $attribute.' outside chroot'
            );
        }
    }

    /**
     * Actions voted EDIT_SETTING until 2.7 still consult the voters of a project deciding it. Moving a node does not:
     * ROLE_ACCESS_NODES_MOVE is enough.
     */
    public function testProjectVoterDenyingEditSettingIsConsulted(): void
    {
        $denyEditSetting = new class extends Voter {
            protected function supports(string $attribute, mixed $subject): bool
            {
                return NodeVoter::EDIT_SETTING === $attribute;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };
        $vote = fn (string $attribute, AccessDecisionStrategyInterface $strategy, ?VoterInterface $projectVoter = null): int => $this
            ->voteWithRoles(['ROLE_ACCESS_NODES_SETTING'], $attribute, $this->createNode(1), strategy: $strategy, projectVoter: $projectVoter);

        foreach ([NodeVoter::TRANSTYPE, NodeVoter::EDIT_HOME] as $attribute) {
            self::assertSame(VoterInterface::ACCESS_GRANTED, $vote($attribute, new UnanimousStrategy()), $attribute);
            self::assertSame(VoterInterface::ACCESS_DENIED, $vote($attribute, new UnanimousStrategy(), $denyEditSetting), $attribute);
            self::assertSame(VoterInterface::ACCESS_GRANTED, $vote($attribute, new AffirmativeStrategy(), $denyEditSetting), $attribute);
        }
        self::assertSame(VoterInterface::ACCESS_GRANTED, $vote(NodeVoter::MOVE, new UnanimousStrategy(), $denyEditSetting));
    }

    public function testWorkflowAttributesAbstainWithoutNodeSubject(): void
    {
        foreach ([NodeVoter::PUBLISH, NodeVoter::UNDELETE, NodeVoter::MOVE, NodeVoter::EDIT_HOME, NodeVoter::TRANSTYPE, NodeVoter::TRANSLATE] as $attribute) {
            self::assertSame(
                VoterInterface::ACCESS_ABSTAIN,
                $this->createVoter()->vote($this->createToken(), null, [$attribute]),
                $attribute
            );
        }
    }
}
