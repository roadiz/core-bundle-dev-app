<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RealmManagementVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RealmVoter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class RealmManagementVoterTest extends TestCase
{
    private const array ALL = [
        RealmManagementVoter::READ,
        RealmManagementVoter::CREATE,
        RealmManagementVoter::EDIT,
        RealmManagementVoter::DELETE,
    ];

    private function roleHierarchyVoter(): RoleHierarchyVoter
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];

        return new RoleHierarchyVoter(new RoleHierarchy($hierarchy));
    }

    /**
     * @param list<string> $roles
     */
    private function token(array $roles): UsernamePasswordToken
    {
        $roles = ['ROLE_BACKEND_USER', ...$roles];

        return new UsernamePasswordToken(new InMemoryUser('test', null, $roles), 'main', $roles);
    }

    /**
     * @param list<string> $roles
     */
    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $voter = new RealmManagementVoter(new AccessDecisionManager([$this->roleHierarchyVoter()]));

        return $voter->vote($this->token($roles), $subject, [$attribute]);
    }

    private function realm(): Realm
    {
        $realm = new Realm();
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setRole('ROLE_REALM_MEMBER');

        return $realm;
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function roleMatrixProvider(): iterable
    {
        yield 'backend user only' => [[], VoterInterface::ACCESS_DENIED];
        yield 'realm nodes only' => [['ROLE_ACCESS_REALM_NODES'], VoterInterface::ACCESS_DENIED];
        yield 'realm member only' => [['ROLE_REALM_MEMBER'], VoterInterface::ACCESS_DENIED];
        yield 'realms' => [['ROLE_ACCESS_REALMS'], VoterInterface::ACCESS_GRANTED];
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
            self::assertSame($expected, $this->vote($roles, $attribute, $this->realm()), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new Tag()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, Realm::class), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'ATTACH', $this->realm()));
        // Lowercase `read` is the realm content access, decided by RealmVoter only.
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], RealmVoter::READ, $this->realm()));
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool}>
     */
    public static function coexistenceProvider(): iterable
    {
        yield 'realm member' => [['ROLE_REALM_MEMBER'], true, false];
        yield 'realms' => [['ROLE_ACCESS_REALMS'], false, true];
        yield 'realm member + realms' => [['ROLE_REALM_MEMBER', 'ROLE_ACCESS_REALMS'], true, true];
        yield 'backend user only' => [[], false, false];
    }

    /**
     * Both voters are registered for realms: `read` stays the content access of RealmVoter,
     * `READ` is the realm management access of RealmManagementVoter.
     *
     * @dataProvider coexistenceProvider
     *
     * @param list<string> $roles
     */
    public function testCoexistsWithRealmVoter(array $roles, bool $contentAccess, bool $managementAccess): void
    {
        $roleHierarchyVoter = $this->roleHierarchyVoter();
        $roleDecisionManager = new AccessDecisionManager([$roleHierarchyVoter]);
        $realmVoter = new RealmVoter($roleDecisionManager, new RequestStack());
        $decisionManager = new AccessDecisionManager([
            $roleHierarchyVoter,
            $realmVoter,
            new RealmManagementVoter($roleDecisionManager),
        ]);
        $token = $this->token($roles);

        self::assertSame($contentAccess, $decisionManager->decide($token, [RealmVoter::READ], $this->realm()));
        self::assertSame($managementAccess, $decisionManager->decide($token, [RealmManagementVoter::READ], $this->realm()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $realmVoter->vote($token, $this->realm(), [RealmManagementVoter::READ]));
    }
}
