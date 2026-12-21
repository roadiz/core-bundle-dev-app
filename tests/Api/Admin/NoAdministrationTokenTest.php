<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Zenstruck\Foundry\Test\Factories;

/**
 * Personal tokens issued without administration (`administration: false`): the administration roles
 * (`roadiz_api.admin.administration_roles`) are never granted, whatever the user's roles. Every request runs in
 * the same kernel, like a worker.
 */
final class NoAdministrationTokenTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const array ADMINISTRATION_ROLES = ['ROLE_SUPERADMIN', 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_SETTINGS', 'ROLE_ACCESS_LOGS'];

    private ?int $setting = null;

    #[\Override]
    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = null !== $this->setting ? $em->find(Setting::class, $this->setting) : null;
        if (null !== $setting) {
            $em->remove($setting);
            $em->flush();
        }

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private static function get(string $uri, string $secret): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * @return iterable<string, array{Persona}>
     */
    public static function administratorProvider(): iterable
    {
        // Superadmin holds ROLE_SUPERADMIN, admin every ROLE_ACCESS_* role directly.
        yield 'superadmin' => [Persona::SUPERADMIN];
        yield 'admin' => [Persona::ADMIN];
    }

    /**
     * @dataProvider administratorProvider
     */
    public function testMeAndCapabilitiesReportReducedRoles(Persona $persona): void
    {
        $secret = self::personaApiToken($persona, administration: false)['secret'];

        $me = self::get('/api/admin/me', $secret);
        self::assertFalse($me['token']['administration']);
        self::assertSame([], array_values(array_intersect(self::ADMINISTRATION_ROLES, $me['roles'])));
        self::assertContains('ROLE_ACCESS_NODES', $me['roles']);
        self::assertContains('ROLE_BACKEND_USER', $me['roles']);

        $capabilities = self::get('/api/admin/capabilities', $secret);
        self::assertEqualsCanonicalizing($me['roles'], $capabilities['roles']);
        self::assertTrue($capabilities['attributes']['CREATE_AT_ROOT']);
        self::assertSame([], array_values(array_intersect(['groups', 'settings', 'users', 'webhooks'], $capabilities['creatable']['entities'])));

        $tokens = self::get('/api/admin/me/tokens', $secret)['hydra:member'];
        $current = array_values(array_filter($tokens, fn (array $token) => true === $token['current']));
        self::assertFalse($current[0]['administration'] ?? null);
    }

    /**
     * Tokens issued before the option (and every token issued without it) keep every role of their user.
     */
    public function testExistingTokensKeepAdministration(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = self::persona(Persona::SUPERADMIN);
        $secret = 'rzp_'.bin2hex(random_bytes(32));
        // Constructor without the administration argument, as the rows the migration defaults to true.
        $em->persist(new ApiToken($user, 'legacy', hash('sha256', $secret), false, new \DateTimeImmutable('+1 day'), ApiTokenOrigin::CONSOLE));
        $em->flush();

        $me = self::get('/api/admin/me', $secret);
        self::assertTrue($me['token']['administration']);
        self::assertContains('ROLE_SUPERADMIN', $me['roles']);
        self::get('/api/admin/logs', $secret);
    }

    public function testAdministrationEndpointsAreRefused(): void
    {
        $restricted = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $full = self::personaApiToken(Persona::SUPERADMIN)['secret'];
        $client = self::createClient();
        $client->disableReboot();

        // Same kernel for both tokens: the reduced roles never leak to the next request, nor the full ones.
        foreach ([[$full, 200], [$restricted, 403], [$full, 200]] as [$secret, $status]) {
            $client->request('GET', '/api/admin/logs', ['auth_bearer' => $secret]);
            self::assertResponseStatusCodeSame($status);
        }
        // Content stays available.
        $client->request('GET', '/api/admin/nodes', ['auth_bearer' => $restricted]);
        self::assertResponseIsSuccessful();
    }

    /**
     * A super admin keeps its own account: preferences are written, its roles stay out of reach.
     */
    public function testSuperAdminKeepsItsOwnAccount(): void
    {
        $secret = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $user = self::persona(Persona::SUPERADMIN);
        try {
            self::createClient()->request('PUT', '/api/admin/me/preferences', ['auth_bearer' => $secret, 'json' => ['preferences' => ['theme' => 'dark']]]);
            self::assertResponseIsSuccessful();
        } finally {
            self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('DELETE FROM api_user_preferences WHERE user_id = ?', [$user->getId()]);
        }

        $token = new PostAuthenticationToken($user, 'api_admin', ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        $checker = self::getContainer()->get('security.access.decision_manager');
        self::assertTrue($checker->decide($token, [UserVoter::EDIT], $user));
        foreach ([UserVoter::EDIT_ROLES, UserVoter::EDIT_SECURITY, UserVoter::EDIT_GROUPS, UserVoter::EDIT_CHROOT, UserVoter::DELETE] as $attribute) {
            self::assertFalse($checker->decide($token, [$attribute], $user), $attribute);
        }
    }

    /**
     * The `settings` and `users` search groups need administration roles: empty for a token without administration.
     */
    public function testSearchOmitsAdministrationGroups(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // Setting names keep lowercase letters only.
        $name = 'noadmin'.implode('', array_map(fn () => \chr(random_int(97, 122)), range(1, 10)));
        $setting = (new Setting())->setName($name);
        $em->persist($setting);
        $em->flush();
        $this->setting = $setting->getId();

        $group = function (array $search, string $key): array {
            foreach ($search['groups'] as $group) {
                if ($key === $group['key']) {
                    return $group;
                }
            }
            self::fail('No '.$key.' group.');
        };
        $full = self::personaApiToken(Persona::SUPERADMIN)['secret'];
        $restricted = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];

        self::assertSame(1, $group(self::get('/api/admin/search?search='.$name, $full), 'settings')['total']);
        self::assertSame(0, $group(self::get('/api/admin/search?search='.$name, $restricted), 'settings')['total']);
        $username = Persona::EDITOR->username();
        self::assertGreaterThanOrEqual(1, $group(self::get('/api/admin/search?search='.$username, $full), 'users')['total']);
        $users = $group(self::get('/api/admin/search?search='.$username, $restricted), 'users');
        self::assertSame(0, $users['total']);
        self::assertSame([], $users['items']);
    }
}
