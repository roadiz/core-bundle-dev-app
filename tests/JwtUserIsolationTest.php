<?php

declare(strict_types=1);

namespace App\Tests;

use Lexik\Bundle\JWTAuthenticationBundle\Security\User\PayloadAwareUserProviderInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The `jwt` user provider (used by API firewalls that trust JWT roles) builds each
 * user from its own token payload: a token never receives the roles of another token
 * previously sent for the same identifier to the same kernel (long-running worker).
 */
final class JwtUserIsolationTest extends KernelTestCase
{
    public function testPreviewPayloadNeverGetsRolesOfAPreviousFullPayload(): void
    {
        $provider = $this->jwtUserProvider();

        $full = $provider->loadUserByIdentifierAndPayload(
            'jwt-isolation',
            ['roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']]
        );
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS'], $full->getRoles());

        $preview = $provider->loadUserByIdentifierAndPayload('jwt-isolation', ['roles' => ['ROLE_BACKEND_USER']]);
        self::assertSame(
            ['ROLE_BACKEND_USER'],
            $preview->getRoles(),
            'A token only grants its own roles, whatever token the same user sent before.'
        );
    }

    public function testFullPayloadNeverGetsRolesOfAPreviousPreviewPayload(): void
    {
        $provider = $this->jwtUserProvider();

        $provider->loadUserByIdentifierAndPayload('jwt-isolation', ['roles' => ['ROLE_BACKEND_USER']]);
        $full = $provider->loadUserByIdentifierAndPayload(
            'jwt-isolation',
            ['roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']]
        );

        self::assertSame(
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS'],
            $full->getRoles(),
            'A token grants its own roles, whatever token the same user sent before.'
        );
    }

    private function jwtUserProvider(): PayloadAwareUserProviderInterface
    {
        self::bootKernel();
        $provider = static::getContainer()->get('security.user.provider.concrete.jwt');
        self::assertInstanceOf(PayloadAwareUserProviderInterface::class, $provider);

        return $provider;
    }
}
