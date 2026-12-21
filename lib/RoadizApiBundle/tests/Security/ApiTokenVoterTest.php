<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ApiTokenVoter;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class ApiTokenVoterTest extends TestCase
{
    private static function user(int $id): User
    {
        $user = new User();
        $user->setUsername('user'.$id);
        $user->setId($id);

        return $user;
    }

    private static function apiToken(User $owner, int $id): ApiToken
    {
        $token = new ApiToken($owner, 'test', str_repeat('0', 64), false, new \DateTimeImmutable('+1 day'), ApiTokenOrigin::CONSOLE);
        (new \ReflectionProperty(ApiToken::class, 'id'))->setValue($token, $id);

        return $token;
    }

    private static function securityToken(User $user, ?bool $readOnly, int $tokenId = 1): TokenInterface
    {
        $token = new PostAuthenticationToken($user, 'api_admin', ['ROLE_BACKEND_USER']);
        if (null !== $readOnly) {
            $token->setAttribute(AdminAuthentication::READ_ONLY, $readOnly);
            $token->setAttribute(AdminAuthentication::TOKEN_ID, $tokenId);
        }

        return $token;
    }

    /**
     * @return iterable<string, array{string, TokenInterface, ApiToken, int}>
     */
    public static function voteProvider(): iterable
    {
        $owner = self::user(1);
        $other = self::user(2);
        $current = self::apiToken($owner, 1);
        $sibling = self::apiToken($owner, 2);
        $foreign = self::apiToken($other, 3);
        $granted = VoterInterface::ACCESS_GRANTED;
        $denied = VoterInterface::ACCESS_DENIED;

        yield 'view own' => [ApiTokenVoter::VIEW_OWN, self::securityToken($owner, true), $sibling, $granted];
        yield 'view foreign' => [ApiTokenVoter::VIEW_OWN, self::securityToken($owner, false), $foreign, $denied];
        yield 'view anonymous' => [ApiTokenVoter::VIEW_OWN, new NullToken(), $sibling, $denied];
        yield 'view in-memory user' => [ApiTokenVoter::VIEW_OWN, new PostAuthenticationToken(new InMemoryUser('user1', null), 'api_admin', []), $sibling, $denied];
        yield 'writable revokes current' => [ApiTokenVoter::REVOKE_OWN, self::securityToken($owner, false), $current, $granted];
        yield 'writable revokes sibling' => [ApiTokenVoter::REVOKE_OWN, self::securityToken($owner, false), $sibling, $granted];
        yield 'writable revokes foreign' => [ApiTokenVoter::REVOKE_OWN, self::securityToken($owner, false), $foreign, $denied];
        yield 'read-only revokes current' => [ApiTokenVoter::REVOKE_OWN, self::securityToken($owner, true), $current, $granted];
        yield 'read-only revokes sibling' => [ApiTokenVoter::REVOKE_OWN, self::securityToken($owner, true), $sibling, $denied];
        yield 'read-only revokes foreign current id' => [ApiTokenVoter::REVOKE_OWN, self::securityToken($other, true, 3), $current, $denied];
        yield 'session revokes sibling' => [ApiTokenVoter::REVOKE_OWN, self::securityToken($owner, null), $sibling, $granted];
        $superAdmin = new PostAuthenticationToken($other, 'api_admin', ['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        yield 'superadmin administers foreign' => [ApiTokenVoter::ADMINISTER, $superAdmin, $current, $granted];
        yield 'user administers own' => [ApiTokenVoter::ADMINISTER, self::securityToken($owner, false), $sibling, $denied];
        yield 'unsupported attribute' => ['EDIT', self::securityToken($owner, false), $sibling, VoterInterface::ACCESS_ABSTAIN];
    }

    private static function voter(): ApiTokenVoter
    {
        return new ApiTokenVoter(new AccessDecisionManager([new RoleVoter()]));
    }

    /**
     * @dataProvider voteProvider
     */
    public function testVote(string $attribute, TokenInterface $token, ApiToken $subject, int $expected): void
    {
        self::assertSame($expected, self::voter()->vote($token, $subject, [$attribute]));
    }

    public function testAbstainsOnOtherSubjects(): void
    {
        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            self::voter()->vote(self::securityToken(self::user(1), false), new \stdClass(), [ApiTokenVoter::REVOKE_OWN])
        );
    }
}
