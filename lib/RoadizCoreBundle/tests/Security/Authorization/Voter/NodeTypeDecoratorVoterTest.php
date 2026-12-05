<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeDecoratorVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class NodeTypeDecoratorVoterTest extends TestCase
{
    private const array ALL = [
        NodeTypeDecoratorVoter::READ,
        NodeTypeDecoratorVoter::CREATE,
        NodeTypeDecoratorVoter::EDIT,
        NodeTypeDecoratorVoter::DELETE,
    ];

    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new NodeTypeDecoratorVoter(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
        $roles = ['ROLE_BACKEND_USER', ...$roles];

        return $voter->vote(
            new UsernamePasswordToken(new InMemoryUser('test', null, $roles), 'main', $roles),
            $subject,
            [$attribute]
        );
    }

    /**
     * @return list<NodeTypeDecorator>
     */
    private static function decorators(): array
    {
        $field = (new NodeTypeField())->setName('content');
        $nodeType = (new NodeType())->setName('Page')->addField($field);

        return [
            NodeTypeDecorator::withNodeType($nodeType, null, NodeTypeDecoratorProperty::NODE_TYPE_COLOR, '#ff0000'),
            NodeTypeDecorator::withNodeType($nodeType, $field, NodeTypeDecoratorProperty::NODE_TYPE_FIELD_VISIBLE, '0'),
        ];
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function roleMatrixProvider(): iterable
    {
        yield 'backend user only' => [[], VoterInterface::ACCESS_DENIED];
        yield 'nodes setting only' => [['ROLE_ACCESS_NODES_SETTING'], VoterInterface::ACCESS_DENIED];
        yield 'node-types' => [['ROLE_ACCESS_NODETYPES'], VoterInterface::ACCESS_GRANTED];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], VoterInterface::ACCESS_GRANTED];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     */
    public function testRoleMatrix(array $roles, int $expected): void
    {
        foreach (self::ALL as $attribute) {
            foreach (self::decorators() as $subject) {
                self::assertSame($expected, $this->vote($roles, $attribute, $subject), $attribute);
            }
        }
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new NodeType()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new NodeTypeField()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, NodeTypeDecorator::class), $attribute);
        }
    }

    /**
     * NodeTypeFieldVoter decides VIEW on a node-type field: neither voter decides the other's votes.
     */
    public function testDoesNotCollideWithNodeTypeFieldVoter(): void
    {
        $fieldVoter = new NodeTypeFieldVoter(new AccessDecisionManager([]));
        $token = new UsernamePasswordToken(new InMemoryUser('test', null, ['ROLE_SUPERADMIN']), 'main', ['ROLE_SUPERADMIN']);

        foreach (self::decorators() as $subject) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], NodeTypeFieldVoter::VIEW, $subject));
            foreach ([NodeTypeFieldVoter::VIEW, ...self::ALL] as $attribute) {
                self::assertSame(VoterInterface::ACCESS_ABSTAIN, $fieldVoter->vote($token, $subject, [$attribute]), $attribute);
            }
        }
    }
}
