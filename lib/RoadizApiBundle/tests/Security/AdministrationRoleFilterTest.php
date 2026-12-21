<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\AdministrationRoleFilter;
use RZ\Roadiz\ApiBundle\Security\AdminTokenAttributesListener;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\AuthenticationTokenCreatedEvent;

/**
 * Tokens without administration: AdministrationRoleFilter and its enforcement point, AdminTokenAttributesListener.
 */
final class AdministrationRoleFilterTest extends TestCase
{
    private const array ADMINISTRATION_ROLES = ['ROLE_SUPERADMIN', 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_SETTINGS', 'ROLE_ACCESS_LOGS'];

    private static function hierarchy(): RoleHierarchy
    {
        return new RoleHierarchy([
            'ROLE_BACKEND_USER' => ['ROLE_USER', 'ROLE_ACCESS_USERS_DETAIL'],
            'ROLE_SUPERADMIN' => ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_SETTINGS', 'ROLE_ACCESS_LOGS', 'ROLE_BACKEND_USER'],
            // A project role grouping a content role and an administration one.
            'ROLE_PROJECT_EDITOR' => ['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_SETTINGS'],
            // Reaches an administration role through another role.
            'ROLE_PROJECT_CHIEF' => ['ROLE_PROJECT_EDITOR', 'ROLE_ACCESS_TAGS'],
        ]);
    }

    private static function filter(): AdministrationRoleFilter
    {
        return new AdministrationRoleFilter(self::hierarchy(), self::ADMINISTRATION_ROLES);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}> user roles, expected token roles
     */
    public static function rolesProvider(): iterable
    {
        yield 'superadmin keeps the roles it reaches that are not administration ones' => [
            ['ROLE_SUPERADMIN'],
            ['ROLE_ACCESS_NODES', 'ROLE_BACKEND_USER', 'ROLE_USER', 'ROLE_ACCESS_USERS_DETAIL'],
        ];
        yield 'a role reaching an administration role is removed, its other roles kept' => [
            ['ROLE_BACKEND_USER', 'ROLE_PROJECT_CHIEF'],
            ['ROLE_BACKEND_USER', 'ROLE_USER', 'ROLE_ACCESS_USERS_DETAIL', 'ROLE_ACCESS_TAGS', 'ROLE_ACCESS_DOCUMENTS'],
        ];
        yield 'direct administration roles are removed' => [
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_LOGS', 'ROLE_ACCESS_NODES'],
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_USER', 'ROLE_ACCESS_USERS_DETAIL'],
        ];
        yield 'no administration role: the reachable roles' => [
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'],
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_USER', 'ROLE_ACCESS_USERS_DETAIL'],
        ];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expected
     *
     * @dataProvider rolesProvider
     */
    public function testWithoutAdministration(array $roles, array $expected): void
    {
        $kept = self::filter()->withoutAdministration($roles);

        self::assertEqualsCanonicalizing($expected, $kept);
        // Closed under the hierarchy: expanding the kept roles again never reaches an administration role.
        self::assertSame([], array_values(array_intersect(self::hierarchy()->getReachableRoleNames($kept), self::ADMINISTRATION_ROLES)));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function authenticate(array $attributes, string $firewall = AdminAuthentication::FIREWALL): TokenInterface
    {
        $user = new InMemoryUser('superadmin', null, ['ROLE_SUPERADMIN']);
        $event = new AuthenticationTokenCreatedEvent(
            new PostAuthenticationToken($user, $firewall, $user->getRoles()),
            new SelfValidatingPassport(new UserBadge('superadmin', fn () => $user, $attributes)),
        );
        (new AdminTokenAttributesListener(self::filter()))($event);

        return $event->getAuthenticatedToken();
    }

    private static function vote(TokenInterface $token, string $attribute, mixed $subject = null): int
    {
        $voter = str_starts_with($attribute, 'ROLE_') ? new RoleHierarchyVoter(self::hierarchy()) : new GroupVoter(self::hierarchy());

        return $voter->vote($token, $subject, [$attribute]);
    }

    public function testTokenWithoutAdministrationHoldsReducedRoles(): void
    {
        $token = self::authenticate([AdminAuthentication::TOKEN_ID => 42, AdminAuthentication::READ_ONLY => false, AdminAuthentication::NO_ADMIN => true]);

        self::assertInstanceOf(PostAuthenticationToken::class, $token);
        self::assertSame(AdminAuthentication::FIREWALL, $token->getFirewallName());
        self::assertSame(42, $token->getAttribute(AdminAuthentication::TOKEN_ID));
        self::assertFalse($token->getAttribute(AdminAuthentication::READ_ONLY));
        self::assertTrue($token->getAttribute(AdminAuthentication::NO_ADMIN));
        self::assertNotContains('ROLE_SUPERADMIN', $token->getRoleNames());
        // ROLE_SUPERADMIN is gone, so the role hierarchy cannot grant what it reaches.
        self::assertSame(VoterInterface::ACCESS_DENIED, self::vote($token, 'ROLE_SUPERADMIN'));
        self::assertSame(VoterInterface::ACCESS_DENIED, self::vote($token, 'ROLE_ACCESS_USERS'));
        self::assertSame(VoterInterface::ACCESS_DENIED, self::vote($token, 'ROLE_ACCESS_SETTINGS'));
        self::assertSame(VoterInterface::ACCESS_GRANTED, self::vote($token, 'ROLE_ACCESS_NODES'));
        self::assertSame(VoterInterface::ACCESS_GRANTED, self::vote($token, 'ROLE_BACKEND_USER'));
        // GroupVoter reads the token roles itself, bypassing the role hierarchy voter: it sees the reduced ones.
        self::assertSame(VoterInterface::ACCESS_DENIED, self::vote($token, GroupVoter::EDIT, (new Group())->setRoles(['ROLE_ACCESS_NODES'])));
    }

    public function testTokenWithAdministrationIsUnchanged(): void
    {
        foreach ([[AdminAuthentication::NO_ADMIN => false], []] as $attributes) {
            $token = self::authenticate([AdminAuthentication::TOKEN_ID => 42, ...$attributes]);

            self::assertSame(['ROLE_SUPERADMIN'], $token->getRoleNames());
            self::assertSame(VoterInterface::ACCESS_GRANTED, self::vote($token, 'ROLE_ACCESS_USERS'));
            self::assertSame(VoterInterface::ACCESS_GRANTED, self::vote($token, GroupVoter::EDIT, (new Group())->setRoles(['ROLE_ACCESS_NODES'])));
        }
    }

    public function testOtherFirewallsAreIgnored(): void
    {
        $token = self::authenticate([AdminAuthentication::NO_ADMIN => true], 'main');

        self::assertSame(['ROLE_SUPERADMIN'], $token->getRoleNames());
        self::assertFalse($token->hasAttribute(AdminAuthentication::NO_ADMIN));
    }
}
