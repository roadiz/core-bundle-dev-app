<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class TagVoterTest extends TestCase
{
    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new TagVoter(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
        $roles = ['ROLE_BACKEND_USER', ...$roles];

        return $voter->vote(
            new UsernamePasswordToken(new InMemoryUser('test', null, $roles), 'main', $roles),
            $subject,
            [$attribute]
        );
    }

    private const array ALL = [
        TagVoter::READ,
        TagVoter::CREATE,
        TagVoter::EDIT,
        TagVoter::DELETE,
        TagVoter::ATTACH,
    ];

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function roleMatrixProvider(): iterable
    {
        $tags = [TagVoter::READ, TagVoter::CREATE, TagVoter::EDIT, TagVoter::ATTACH];

        yield 'backend user only' => [[], []];
        yield 'tags delete only' => [['ROLE_ACCESS_TAGS_DELETE'], [TagVoter::DELETE]];
        yield 'nodes only' => [['ROLE_ACCESS_NODES'], [TagVoter::ATTACH]];
        yield 'tags' => [['ROLE_ACCESS_TAGS'], $tags];
        yield 'tags + delete' => [['ROLE_ACCESS_TAGS', 'ROLE_ACCESS_TAGS_DELETE'], self::ALL];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::ALL];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     * @param list<string> $granted
     */
    public function testRoleMatrix(array $roles, array $granted): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(
                \in_array($attribute, $granted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $attribute, new Tag()),
                $attribute
            );
        }
    }

    public function testLockedTagCannotBeDeletedEvenBySuperadmin(): void
    {
        $tag = (new Tag())->setLocked(true);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(['ROLE_SUPERADMIN'], TagVoter::DELETE, $tag));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_SUPERADMIN'], TagVoter::EDIT, $tag));
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new Folder()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, Tag::class), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'MOVE', new Tag()));
    }
}
