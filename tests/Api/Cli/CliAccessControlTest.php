<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * Firewall and access_control of the `api_cli` surface: PUBLIC_ACCESS on the exact token, code
 * exchange and rotation paths only, every other /api/cli/ path denied, back-office pages on `main`, and
 * a public resource whose path starts with `/api/cli` (e.g. `/api/clients`) keeps the rules of
 * the `api` firewall.
 */
final class CliAccessControlTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, string|null, list<string>|null}>
     */
    public static function pathProvider(): iterable
    {
        yield 'token path' => ['POST', '/api/cli/token', 'api_cli', ['PUBLIC_ACCESS']];
        yield 'exchange path' => ['POST', '/api/cli/token/exchange', 'api_cli', ['PUBLIC_ACCESS']];
        yield 'exchange path prefix' => ['POST', '/api/cli/token/exchanges', 'api_cli', ['ROLE_BACKEND_USER']];
        yield 'exchange path with trailing slash' => ['POST', '/api/cli/token/exchange/', 'api_cli', ['ROLE_BACKEND_USER']];
        yield 'rotation path' => ['POST', '/api/cli/token/rotate', 'api_cli', ['PUBLIC_ACCESS']];
        yield 'rotation path with trailing slash' => ['POST', '/api/cli/token/rotate/', 'api_cli', ['ROLE_BACKEND_USER']];
        yield 'refresh path' => ['POST', '/api/cli/token/refresh', 'api_cli', ['PUBLIC_ACCESS']];
        yield 'refresh path with trailing slash' => ['POST', '/api/cli/token/refresh/', 'api_cli', ['ROLE_BACKEND_USER']];
        yield 'authorize page' => ['GET', '/rz-admin/cli/authorize', 'main', ['ROLE_BACKEND_USER']];
        yield 'token creation page' => ['POST', '/rz-admin/cli/tokens', 'main', ['ROLE_BACKEND_USER']];
        yield 'own token list' => ['GET', '/rz-admin/api/tokens', 'main', ['ROLE_BACKEND_USER']];
        yield 'token revocation of a user' => ['POST', '/rz-admin/users/edit/1/tokens/1/revoke', 'main', ['ROLE_BACKEND_USER']];
        yield 'token path with trailing slash' => ['POST', '/api/cli/token/', 'api_cli', ['ROLE_BACKEND_USER']];
        yield 'token path prefix' => ['POST', '/api/cli/tokens', 'api_cli', ['ROLE_BACKEND_USER']];
        yield 'other cli path' => ['GET', '/api/cli/whatever', 'api_cli', ['ROLE_BACKEND_USER']];
        yield '/api/clients read' => ['GET', '/api/clients', 'api', null];
        yield '/api/clients write' => ['POST', '/api/clients', 'api', ['ROLE_BACKEND_USER']];
        yield '/api/cli without slash' => ['GET', '/api/cli', 'api', null];
        yield '/api/cli.json' => ['GET', '/api/cli.json', 'api', null];
    }

    /**
     * @param list<string>|null $roles
     *
     * @dataProvider pathProvider
     */
    public function testFirewallAndAccessControl(string $method, string $path, string $firewall, ?array $roles): void
    {
        $request = Request::create($path, $method);

        $firewallMap = self::getContainer()->get('security.firewall.map');
        self::assertInstanceOf(FirewallMap::class, $firewallMap);
        self::assertSame($firewall, $firewallMap->getFirewallConfig($request)?->getName());

        $accessMap = self::getContainer()->get('security.access_map');
        self::assertInstanceOf(AccessMapInterface::class, $accessMap);
        self::assertSame($roles, $accessMap->getPatterns($request)[0]);
    }
}
