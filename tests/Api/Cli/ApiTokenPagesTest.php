<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Test\Factories;

/**
 * Back-office pages listing and revoking personal API tokens: `/rz-admin/api/tokens` (own ones) and
 * `/rz-admin/users/edit/{id}/tokens` (superadmins only), with the rights of `/api/admin/me/tokens` and
 * `/api/admin/users/{id}/tokens`. Tokens are created on `/rz-admin/cli/tokens` only (CliTokenPageTest).
 */
final class ApiTokenPagesTest extends WebTestCase
{
    use PersonaClientTrait;
    use Factories;

    private const string URI = '/rz-admin/api/tokens';

    public function testOwnTokensAreListedWithoutSecret(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        ['token' => $token, 'secret' => $secret] = self::issue($user, 'my agent', readOnly: true, administration: false);
        $revoked = self::issue($user, 'revoked one')['token'];
        $revoked->revoke();
        $other = self::issue($this->createUser(), 'not mine')['token'];
        self::em()->flush();
        $client->loginUser($user, 'main');

        $crawler = $client->request('GET', self::URI);

        self::assertResponseIsSuccessful();
        self::assertSecured();
        $table = $crawler->filter('.content-api-tokens table');
        self::assertCount(1, $table->filter('caption'));
        self::assertCount(7, $table->filter('thead th[scope=col]'));
        self::assertSame(['my agent'], $table->filter('tbody th[scope=row]')->each(fn (Crawler $cell) => $cell->text()));
        $row = $table->filter('tbody tr')->text();
        self::assertStringContainsString($token->getExpiresAt()->format('Y-m-d'), $row);
        self::assertStringNotContainsString('api_token.', $crawler->filter('.content-api-tokens')->html());
        self::assertStringContainsString('my agent', (string) $table->filter('tbody a')->attr('aria-label'));
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString($secret, $html);
        self::assertStringNotContainsString(ApiTokenIssuer::hashSecret($secret), $html);
        self::assertStringNotContainsString((string) $other->getName(), $html);

        // Creation keeps its own guarded page; both pages link to each other.
        self::assertCount(1, $crawler->filter('.content-header-action-menu a[href="/rz-admin/cli/tokens"]'));
        self::loginRecently($client, $user);
        $crawler = $client->request('GET', '/rz-admin/cli/tokens');
        self::assertCount(1, $crawler->filter('.content-cli-tokens a[href="'.self::URI.'"]'));
    }

    public function testRevokedTokenNoLongerAuthenticates(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        ['token' => $token, 'secret' => $secret] = self::issue($user, 'my agent');
        $kept = self::issue($user, 'kept')['secret'];
        self::assertAuthenticates($client, $secret, 200);
        $client->loginUser($user, 'main');
        $uri = self::URI.'/'.$token->getId().'/revoke';

        // The confirmation page changes nothing.
        $crawler = $client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        self::assertSecured();
        self::assertStringNotContainsString(ApiTokenIssuer::hashSecret($secret), (string) $client->getResponse()->getContent());
        self::assertNull(self::revokedAt($token));

        $client->submit($crawler->filter('.content-api-token-revoke form')->form());
        self::assertResponseRedirects(self::URI);
        self::assertSecured();
        self::assertLoggedOn('Personal API token “my agent” was revoked.', $user);
        self::assertNotNull(self::revokedAt($token));

        $crawler = $client->followRedirect();
        self::assertSame(['kept'], $crawler->filter('.content-api-tokens tbody th')->each(fn (Crawler $cell) => $cell->text()));
        $client->request('GET', $uri);
        self::assertResponseStatusCodeSame(404);
        self::assertAuthenticates($client, $secret, 401);
        self::assertAuthenticates($client, $kept, 200);
    }

    public function testBrowserApplicationSessionIsOneRowRevokedAsAWhole(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        $first = self::issue($user, 'spa', origin: ApiTokenOrigin::WEB, sessionExpiresAt: new \DateTimeImmutable('+1 day'))['token'];
        $current = $first->rotate(ApiTokenIssuer::hashSecret('rzp_'.bin2hex(random_bytes(32))), 'sealed', new \DateTimeImmutable('+1 hour'), new \DateTimeImmutable());
        self::em()->persist($current);
        self::em()->flush();
        $client->loginUser($user, 'main');

        $crawler = $client->request('GET', self::URI);
        self::assertCount(1, $crawler->filter('.content-api-tokens tbody tr'));

        // From a page displayed before the rotation.
        $crawler = $client->request('GET', self::URI.'/'.$first->getId().'/revoke');
        $client->submit($crawler->filter('.content-api-token-revoke form')->form());
        self::assertResponseRedirects(self::URI);
        self::assertNotNull(self::revokedAt($first));
        self::assertNotNull(self::revokedAt($current));
    }

    public function testRevocationNeedsAFormToken(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        $token = self::issue($user, 'my agent')['token'];
        $client->loginUser($user, 'main');

        foreach ([[], ['_token' => 'invalid']] as $parameters) {
            $client->request('POST', self::URI.'/'.$token->getId().'/revoke', $parameters);
            self::assertResponseStatusCodeSame(400);
            self::assertSecured();
        }
        self::assertNull(self::revokedAt($token));
    }

    /**
     * As the API: the list is refused before reading the user (403), a token of a user one may not view is a 404.
     */
    public function testTokensOfAnotherUserAreRefused(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        $token = self::issue($user, 'not yours')['token'];
        $superAdmin = self::persona(Persona::SUPERADMIN);
        $superAdminToken = self::personaApiToken(Persona::SUPERADMIN)['token'];

        foreach ([
            [Persona::EDITOR, $user, $token, 404],
            [Persona::USER_MANAGER, $user, $token, 403],
            [Persona::USER_MANAGER, $superAdmin, $superAdminToken, 404],
            [Persona::USER_MANAGER_CHROOTED, $user, $token, 404],
        ] as [$persona, $owner, $target, $status]) {
            self::loginPersona($client, $persona);
            $client->request('GET', self::URI.'/'.$target->getId().'/revoke');
            self::assertResponseStatusCodeSame(404, $persona->value);
            $list = '/rz-admin/users/edit/'.$owner->getId().'/tokens';
            $client->request('GET', $list);
            self::assertResponseStatusCodeSame(403, $persona->value);
            foreach (['GET', 'POST'] as $method) {
                $client->request($method, $list.'/'.$target->getId().'/revoke');
                self::assertResponseStatusCodeSame($status, $persona->value.' '.$method);
            }
            self::assertNull(self::revokedAt($target));
        }
    }

    public function testSuperAdminListsAndRevokesTokensOfAUser(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        ['token' => $token, 'secret' => $secret] = self::issue($user, 'their agent');
        $other = self::issue($this->createUser(), 'other')['token'];
        self::loginPersona($client, Persona::SUPERADMIN);
        $list = '/rz-admin/users/edit/'.$user->getId().'/tokens';

        $crawler = $client->request('GET', $list);
        self::assertResponseIsSuccessful();
        self::assertSecured();
        self::assertSame('their agent', $crawler->filter('.content-api-tokens tbody th')->text());
        self::assertStringNotContainsString(ApiTokenIssuer::hashSecret($secret), (string) $client->getResponse()->getContent());
        // Nobody creates a token for somebody else.
        self::assertCount(0, $crawler->filter('.content-header-action-menu a[href="/rz-admin/cli/tokens"]'));

        // A token of another user is never read through this user.
        $client->request('GET', $list.'/'.$other->getId().'/revoke');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/rz-admin/users/edit/999999999/tokens');
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $list.'/'.$token->getId().'/revoke');
        self::assertResponseStatusCodeSame(400);
        self::assertNull(self::revokedAt($token));

        $crawler = $client->click($crawler->filter('.content-api-tokens tbody a')->link());
        $client->submit($crawler->filter('.content-api-token-revoke form')->form());
        self::assertResponseRedirects($list);
        self::assertLoggedOn('Personal API token “their agent” of user “'.$user->getUsername().'” was revoked.', $user);
        self::assertNotNull(self::revokedAt($token));
        self::assertAuthenticates($client, $secret, 401);
    }

    public function testAnonymousIsRedirectedToTheLogin(): void
    {
        $client = self::createClient();
        foreach ([self::URI, self::URI.'/1/revoke', '/rz-admin/users/edit/1/tokens', '/rz-admin/users/edit/1/tokens/1/revoke'] as $uri) {
            $client->request('GET', $uri);
            self::assertResponseRedirects();
            self::assertStringContainsString('/rz-admin/login', (string) $client->getResponse()->headers->get('Location'));
        }
    }

    public function testImpersonatedSessionIsRefused(): void
    {
        $client = self::createClient();
        // Impersonating a superadmin gives no access to the pages about other users either.
        $superAdmin = self::persona(Persona::SUPERADMIN);
        $token = self::personaApiToken(Persona::SUPERADMIN)['token'];
        $original = new UsernamePasswordToken($superAdmin, 'main', $superAdmin->getRoles());
        self::loginRecently($client, $superAdmin, token: new SwitchUserToken($superAdmin, 'main', $superAdmin->getRoles(), $original));
        $list = '/rz-admin/users/edit/'.$superAdmin->getId().'/tokens';

        foreach ([self::URI, $list] as $uri) {
            $client->request('GET', $uri);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $uri.'/'.$token->getId().'/revoke');
            self::assertResponseStatusCodeSame(403);
        }
        self::assertNull(self::revokedAt($token));

        $crawler = $client->request('GET', '/rz-admin/users/edit/'.$superAdmin->getId().'/security');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="'.self::URI.'"], a[href="'.$list.'"]'));
    }

    public function testMenuEntries(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        $security = '/rz-admin/users/edit/'.$user->getId().'/security';
        $link = 'a[href="/rz-admin/users/edit/'.$user->getId().'/tokens"]';

        foreach ([[Persona::SUPERADMIN, 1], [Persona::USER_MANAGER, 0]] as [$persona, $count]) {
            self::loginPersona($client, $persona);
            $crawler = $client->request('GET', $security);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('.user-actions a[href="'.self::URI.'"]'), $persona->value);
            self::assertCount($count, $crawler->filter('.user-edit-navigation '.$link), $persona->value);
        }

        // The tab of the current user is their own page, where they create tokens.
        $superAdmin = self::persona(Persona::SUPERADMIN);
        self::loginPersona($client, Persona::SUPERADMIN);
        $crawler = $client->request('GET', '/rz-admin/users/edit/'.$superAdmin->getId().'/security');
        $crawler = $client->click($crawler->filter('.user-edit-navigation a[href="'.self::URI.'"]')->link());
        self::assertSame('Personal API tokens', $crawler->filter('.user-edit-navigation .uk-active')->text());
        $crawler = $client->request('GET', '/rz-admin/users/edit/'.$user->getId().'/tokens');
        self::assertSame('Personal API tokens', $crawler->filter('.user-edit-navigation .uk-active')->text());

        // Single sign-on account without User entity: no personal token.
        self::loginRecently($client, self::openIdAccount());
        $crawler = $client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="'.self::URI.'"]'));
        $client->request('GET', self::URI);
        self::assertResponseStatusCodeSame(403);
    }

    private static function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private static function assertSecured(): void
    {
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertResponseHeaderSame('content-security-policy', "frame-ancestors 'none'");
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
    }

    private static function assertAuthenticates(KernelBrowser $client, string $secret, int $status): void
    {
        $client->request('GET', '/api/admin/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseStatusCodeSame($status);
    }

    private static function assertLoggedOn(string $message, User $user): void
    {
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertNotEmpty(array_filter($handler->getRecords(), fn ($record) => $record->message === $message
            && ($record->context['entity'] ?? null) instanceof User
            && $record->context['entity']->getId() === $user->getId()));
    }

    private static function revokedAt(ApiToken $token): mixed
    {
        return self::em()->getConnection()->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$token->getId()]) ?: null;
    }

    /**
     * @return array{token: ApiToken, secret: string}
     */
    private static function issue(
        User $user,
        string $name,
        bool $readOnly = false,
        bool $administration = true,
        ApiTokenOrigin $origin = ApiTokenOrigin::CONSOLE,
        ?\DateTimeImmutable $sessionExpiresAt = null,
    ): array {
        return self::getContainer()->get(ApiTokenIssuer::class)->issue($user, $name, $origin, $readOnly, administration: $administration, sessionExpiresAt: $sessionExpiresAt);
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('token_pages_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        self::em()->persist($user);
        self::em()->flush();

        return $user;
    }
}
