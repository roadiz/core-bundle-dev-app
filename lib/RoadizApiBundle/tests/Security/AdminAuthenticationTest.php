<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\Token\JWTPostAuthenticationToken;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Defense in depth of admin providers and processors: only a personal token of the `api_admin`
 * firewall, for a managed User entity with ROLE_BACKEND_USER.
 */
final class AdminAuthenticationTest extends TestCase
{
    private static function user(): User
    {
        $user = new User();
        $user->setUsername('test');
        $user->setId(42);

        return $user;
    }

    private static function adminToken(User $user, string $firewall = 'api_admin'): PostAuthenticationToken
    {
        $token = new PostAuthenticationToken($user, $firewall, ['ROLE_BACKEND_USER']);
        $token->setAttribute(AdminAuthentication::TOKEN_ID, 7);

        return $token;
    }

    private function authentication(?TokenInterface $token, bool $managed = true, bool $backendUser = true): AdminAuthentication
    {
        $storage = new TokenStorage();
        $storage->setToken($token);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('contains')->willReturn($managed);
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($backendUser);

        return new AdminAuthentication($storage, $authorizationChecker, $entityManager);
    }

    public function testPersonalTokenOfAdminFirewall(): void
    {
        $user = self::user();
        $authentication = $this->authentication(self::adminToken($user));

        self::assertSame($user, $authentication->getUser());
        self::assertSame(7, $authentication->getApiTokenId());
    }

    /**
     * @return iterable<string, array{?TokenInterface, bool, bool}>
     */
    public static function refusedProvider(): iterable
    {
        $user = self::user();
        $withoutId = new PostAuthenticationToken($user, 'api_admin', []);
        $stringId = self::adminToken($user);
        $stringId->setAttribute(AdminAuthentication::TOKEN_ID, '7');
        $jwt = new JWTPostAuthenticationToken($user, 'api', ['ROLE_BACKEND_USER'], 'jwt');
        $jwt->setAttribute(AdminAuthentication::TOKEN_ID, 7);
        $session = new UsernamePasswordToken($user, 'api_admin', ['ROLE_BACKEND_USER']);
        $session->setAttribute(AdminAuthentication::TOKEN_ID, 7);

        yield 'anonymous' => [null, true, true];
        yield 'JWT of the api firewall' => [$jwt, true, true];
        yield 'token of another firewall' => [self::adminToken($user, 'api'), true, true];
        yield 'not a post-authentication token' => [$session, true, true];
        yield 'without personal token id' => [$withoutId, true, true];
        yield 'non integer personal token id' => [$stringId, true, true];
        yield 'not a User entity' => [self::adminToken($user, 'api_admin'), false, true];
        yield 'without ROLE_BACKEND_USER' => [self::adminToken($user), true, false];
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testRefused(?TokenInterface $token, bool $managed, bool $backendUser): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->authentication($token, $managed, $backendUser)->getUser();
    }

    public function testInMemoryUserIsRefused(): void
    {
        $token = new PostAuthenticationToken(new InMemoryUser('test', null, ['ROLE_BACKEND_USER']), 'api_admin', []);
        $token->setAttribute(AdminAuthentication::TOKEN_ID, 7);

        $this->expectException(UnauthorizedHttpException::class);
        $this->authentication($token)->getApiTokenId();
    }
}
