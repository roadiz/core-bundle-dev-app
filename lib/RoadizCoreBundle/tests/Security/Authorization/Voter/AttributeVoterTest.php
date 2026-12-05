<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter as V;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class AttributeVoterTest extends TestCase
{
    private const array ATTRIBUTES = [V::READ, V::CREATE, V::EDIT, V::DELETE];

    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new V(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
        $roles = ['ROLE_BACKEND_USER', ...$roles];

        return $voter->vote(
            new UsernamePasswordToken(new InMemoryUser('test', null, $roles), 'main', $roles),
            $subject,
            [$attribute]
        );
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function roleMatrixProvider(): iterable
    {
        yield 'backend user only' => [[], [], []];
        yield 'attributes' => [['ROLE_ACCESS_ATTRIBUTES'], [V::READ, V::CREATE, V::EDIT], self::ATTRIBUTES];
        yield 'attributes delete' => [['ROLE_ACCESS_ATTRIBUTES_DELETE'], [V::DELETE], []];
        yield 'all attributes roles' => [['ROLE_ACCESS_ATTRIBUTES', 'ROLE_ACCESS_ATTRIBUTES_DELETE'], self::ATTRIBUTES, self::ATTRIBUTES];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::ATTRIBUTES, self::ATTRIBUTES];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     * @param list<string> $grantedOnAttribute
     * @param list<string> $grantedOnGroup
     */
    public function testRoleMatrix(array $roles, array $grantedOnAttribute, array $grantedOnGroup): void
    {
        $group = (new AttributeGroup())->setCanonicalName('dimensions');
        $attribute = (new Attribute())->setCode('width')->setGroup($group);

        foreach (self::ATTRIBUTES as $voterAttribute) {
            self::assertSame(
                \in_array($voterAttribute, $grantedOnAttribute, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $voterAttribute, $attribute),
                'attribute '.$voterAttribute
            );
            self::assertSame(
                \in_array($voterAttribute, $grantedOnGroup, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $voterAttribute, $group),
                'group '.$voterAttribute
            );
        }
    }

    public function testAbstainsOnUnsupportedSubjectOrAttribute(): void
    {
        foreach (self::ATTRIBUTES as $voterAttribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $voterAttribute, null), $voterAttribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $voterAttribute, Attribute::class), $voterAttribute);
            // Attribute values and documents are not decided here.
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $voterAttribute, new AttributeValue()), $voterAttribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $voterAttribute, new AttributeDocuments(new Attribute(), new Document())), $voterAttribute);
        }
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'EXPORT', new Attribute()));
    }
}
