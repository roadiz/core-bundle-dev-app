<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests;

use App\Kernel;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Explorer\EntityExplorerItem;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderLocator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * A project without RoadizRozierBundle (HeadlessKernel): its login page, the pages behind it, and both APIs.
 */
final class HeadlessTest extends WebTestCase
{
    use Factories;
    use PersonaClientTrait;

    private const string LOGIN = '/rz-admin/login';
    private const string TOKENS = '/rz-admin/api/tokens';
    private const string CREATE_TOKEN = '/rz-admin/cli/tokens';
    private const string DOCS = '/rz-admin/api/docs';
    private const string CONSENT = '/rz-admin/cli/authorize?client_name=laptop&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM&code_challenge_method=S256&redirect_uri=http%3A%2F%2F127.0.0.1%3A53682%2Fcallback&response_type=code&state=xyz';
    private const string EXTERNAL = 'https://evil.example.test/';

    #[\Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return ($options['rozier'] ?? false) ? new Kernel('test', false) : new HeadlessKernel('test', false);
    }

    /**
     * @return array<string, string>
     */
    private static function loginRoutes(): array
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $routes = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            if (\in_array($route->getPath(), [self::LOGIN, '/rz-admin/logout'], true)) {
                $routes[$name] = $route->getPath();
            }
        }
        ksort($routes);

        return $routes;
    }

    public function testRozierIsNotRegistered(): void
    {
        self::bootKernel();

        self::assertArrayNotHasKey('RoadizRozierBundle', (array) self::getContainer()->getParameter('kernel.bundles'));
        self::assertSame(['roadiz_api_login' => self::LOGIN, 'roadiz_api_logout' => '/rz-admin/logout'], self::loginRoutes());
    }

    /**
     * Node-type files may still name the former class of the back-office.
     */
    public function testExplorerProvidersLabelEntities(): void
    {
        self::bootKernel();
        $locator = self::getContainer()->get(ExplorerProviderLocator::class);
        self::assertInstanceOf(ExplorerProviderLocator::class, $locator);

        $items = $locator->getProvider('RZ\Roadiz\RozierBundle\Explorer\Provider\UsersProvider')->getItems();

        self::assertNotEmpty($items);
        self::assertInstanceOf(EntityExplorerItem::class, $items[0]);
        self::assertNotSame('', $items[0]->getDisplayable());
    }

    public function testLoginPageOfRozierIsKept(): void
    {
        self::bootKernel(['rozier' => true]);

        self::assertSame(['loginPage' => self::LOGIN, 'logoutPage' => '/rz-admin/logout'], self::loginRoutes());
    }

    public function testDocumentedSecurityConfigurationIsTheTestedOne(): void
    {
        $page = file_get_contents(\dirname(__DIR__, 3).'/docs/developer/optional-bundles/api-bundle-without-rozier.md');

        self::assertStringContainsString("```yaml\n".file_get_contents(__DIR__.'/Fixtures/headless_security.yaml')."```\n", (string) $page);
    }

    public function testLoginPageIsAccessibleAndNeitherCachedNorFramed(): void
    {
        $client = self::client();
        $crawler = $client->request('GET', self::LOGIN);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertResponseHeaderSame('content-security-policy', "frame-ancestors 'none'");
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
        self::assertSame('en', $crawler->filter('html')->attr('lang'));
        self::assertSame('Log in', $crawler->filter('h1')->text());
        foreach (['username' => 'username', 'password' => 'current-password'] as $name => $autocomplete) {
            $input = $crawler->filter('input[name='.$name.']');
            self::assertSame($autocomplete, $input->attr('autocomplete'));
            self::assertCount(1, $crawler->filter('label[for='.$input->attr('id').']'));
        }
        self::assertCount(0, $crawler->filter('form.logout'));

        $translator = self::getContainer()->get('translator');
        self::assertSame('Connexion', $translator->trans('api_login.title', locale: 'fr'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'token list' => [self::TOKENS];
        yield 'token creation page' => [self::CREATE_TOKEN];
        yield 'consent page' => [self::CONSENT];
        yield 'Swagger UI' => [self::DOCS];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testLoginGoesBackToTheRequestedPage(string $page): void
    {
        $client = self::client();
        $client->request('GET', $page);
        self::assertResponseRedirects('http://localhost'.self::LOGIN);

        self::login($client, Persona::EDITOR);

        self::assertResponseRedirects('http://localhost'.$page);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testLoginRenewsTheSessionAndIsRecorded(): void
    {
        $client = self::client();
        $client->request('GET', self::LOGIN);
        $anonymousSession = $client->getCookieJar()->get('MOCKSESSID')?->getValue();
        $start = new \DateTime('-1 second');

        self::login($client, Persona::EDITOR);

        self::assertResponseRedirects(self::TOKENS);
        self::assertNotNull($anonymousSession);
        self::assertNotSame($anonymousSession, $client->getCookieJar()->get('MOCKSESSID')?->getValue());
        self::assertGreaterThan($start, self::persona(Persona::EDITOR)->getLastLogin());
        self::assertTrue(self::logs()->hasRecordThatPasses(
            static fn ($record): bool => 'User logged in successfully.' === $record['message']
                && Persona::EDITOR->username() === ($record['context']['username'] ?? null)
                && 'main' === ($record['context']['firewall'] ?? null),
            \Monolog\Level::Info,
        ));

        // Already logged in.
        $client->request('GET', self::LOGIN);
        self::assertResponseRedirects(self::TOKENS);
    }

    public function testTokenIsIssuedAfterLoginAndOpensTheAdminApi(): void
    {
        $client = self::client();
        self::login($client, Persona::EDITOR);

        $crawler = $client->request('GET', self::CREATE_TOKEN);
        $crawler = $client->submit($crawler->filter('.content-cli-tokens form')->form(['name' => 'headless', 'password' => PersonaStory::TEST_PASSWORD]));
        self::assertResponseIsSuccessful();
        $secret = $crawler->filter('.api-token-secret')->text();

        $client->request('GET', '/api/admin/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(Persona::EDITOR->username(), (string) $client->getResponse()->getContent());

        // The session alone never opens the admin API.
        $client->request('GET', '/api/admin/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testConsentIssuesACode(): void
    {
        $client = self::client();
        self::login($client, Persona::EDITOR);

        $crawler = $client->request('GET', self::CONSENT);
        $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));

        self::assertStringStartsWith('http://127.0.0.1:53682/callback?code=', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testOldSessionLogsInAgainThenGoesBackToThePage(): void
    {
        $client = self::client();
        self::loginRecently($client, self::persona(Persona::EDITOR), time() - 3600);

        $crawler = $client->request('GET', self::CREATE_TOKEN);
        $client->submit($crawler->filter('.content-cli-reauthenticate form')->form());
        self::assertResponseRedirects(self::CREATE_TOKEN);
        $client->followRedirect();
        self::assertResponseRedirects('http://localhost'.self::LOGIN);

        self::login($client, Persona::EDITOR);
        $crawler = $client->followRedirect();
        self::assertCount(1, $crawler->filter('.content-cli-tokens form'));
    }

    public function testFailuresGetTheSameAnswer(): void
    {
        $answers = [];
        foreach (['nobody_'.uniqid(), Persona::EDITOR->username(), Persona::USER_DISABLED->username(), Persona::USER_EXPIRED->username()] as $username) {
            $client = self::client();
            self::submit($client, ['username' => $username, 'password' => 'wrong-password']);
            self::assertResponseRedirects('http://localhost'.self::LOGIN);
            self::assertTrue(self::logs()->hasRecordThatPasses(
                static fn ($record): bool => $username === ($record['context']['username'] ?? null),
                \Monolog\Level::Error,
            ), 'The failure is logged.');

            $crawler = $client->followRedirect();
            $content = (string) $client->getResponse()->getContent();
            self::assertStringNotContainsString($username, $content);
            self::assertSame('Invalid credentials.', $crawler->filter('[role=alert]')->text());
            self::assertCount(1, $crawler->filter('form[aria-describedby=login_error]'));
            $answers[] = preg_replace('/name="_csrf_token" value="[^"]+"/', '', $content);
        }

        self::assertCount(1, array_unique($answers));
    }

    /**
     * As in the back-office, the status of an account is only given with its password.
     */
    public function testUnusableAccountIsRefused(): void
    {
        foreach ([Persona::USER_DISABLED, Persona::USER_EXPIRED, Persona::CREDENTIALS_EXPIRED] as $persona) {
            $client = self::client();
            self::login($client, $persona);
            self::assertResponseRedirects('http://localhost'.self::LOGIN);
            self::assertNotSame('', $client->followRedirect()->filter('[role=alert]')->text());

            $client->request('GET', self::TOKENS);
            self::assertResponseRedirects('http://localhost'.self::LOGIN);
        }
    }

    public function testCsrfTokenIsRequired(): void
    {
        $client = self::client();
        $client->request('POST', self::LOGIN, ['username' => Persona::EDITOR->username(), 'password' => PersonaStory::TEST_PASSWORD]);
        self::assertResponseRedirects('http://localhost'.self::LOGIN);

        $client->request('GET', self::TOKENS);
        self::assertResponseRedirects('http://localhost'.self::LOGIN);
    }

    public function testLoginIsThrottled(): void
    {
        $client = self::client();
        $user = $this->createUser();
        for ($i = 0; $i < 3; ++$i) {
            self::submit($client, ['username' => $user->getUsername(), 'password' => 'wrong-password']);
        }

        self::submit($client, ['username' => $user->getUsername(), 'password' => PersonaStory::TEST_PASSWORD]);

        self::assertResponseRedirects('http://localhost'.self::LOGIN);
        self::assertStringContainsString('Too many failed login attempts', $client->followRedirect()->filter('[role=alert]')->text());
        $client->request('GET', self::TOKENS);
        self::assertResponseRedirects('http://localhost'.self::LOGIN);
    }

    public function testExternalTargetIsIgnored(): void
    {
        $query = '?'.http_build_query(['_target_path' => self::EXTERNAL, '_failure_path' => self::EXTERNAL]);
        foreach ([PersonaStory::TEST_PASSWORD => self::TOKENS, 'wrong-password' => 'http://localhost'.self::LOGIN] as $password => $location) {
            $client = self::client();
            $token = $client->request('GET', self::LOGIN.$query)->filter('input[name=_csrf_token]')->attr('value');
            $client->request('POST', self::LOGIN.$query, [
                'username' => Persona::EDITOR->username(),
                'password' => $password,
                '_csrf_token' => $token,
                '_target_path' => self::EXTERNAL,
                '_failure_path' => self::EXTERNAL,
            ], server: ['HTTP_REFERER' => self::EXTERNAL]);

            self::assertResponseRedirects($location);
        }
    }

    public function testFrontOfficeAccountDoesNotReachThePages(): void
    {
        $client = self::client();
        self::login($client, Persona::PUBLIC_USER);

        foreach (self::pageProvider() as [$page]) {
            $client->request('GET', $page);
            self::assertResponseStatusCodeSame(403);
        }

        // Another account may log in, or this one log out.
        $crawler = $client->request('GET', self::LOGIN);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form.logout'));
    }

    public function testLogoutNeedsItsForm(): void
    {
        $client = self::client();
        self::login($client, Persona::EDITOR);

        foreach (['GET', 'POST'] as $method) {
            $client->request($method, '/rz-admin/logout');
            self::assertResponseStatusCodeSame(403);
        }

        $crawler = $client->request('GET', self::TOKENS);
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('form.logout')->form());
        self::assertResponseRedirects('http://localhost'.self::LOGIN);

        $client->request('GET', self::TOKENS);
        self::assertResponseRedirects('http://localhost'.self::LOGIN);
    }

    public function testSecondFactorIsRequired(): void
    {
        $client = self::client();
        self::login($client, Persona::USER_2FA);

        foreach (self::pageProvider() as [$page]) {
            $client->request('GET', $page);
            self::assertResponseRedirects('http://localhost/2fa');
        }

        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('form[action$="/2fa_check"]')->form(['_auth_code' => self::personaTotpCode()]));
        $client->request('GET', self::TOKENS);
        self::assertResponseIsSuccessful();

        foreach (['', '/disable', '/backup-codes'] as $path) {
            $client->request('GET', '/rz-admin/two-factor'.$path);
            self::assertResponseIsSuccessful();
        }
    }

    public function testSecondFactorCanBeCancelled(): void
    {
        $client = self::client();
        self::login($client, Persona::USER_2FA);

        $crawler = $client->request('GET', '/2fa');
        $client->click($crawler->filter('a.login-link')->link());
        self::assertResponseRedirects('http://localhost'.self::LOGIN);

        $client->request('GET', self::TOKENS);
        self::assertResponseRedirects('http://localhost'.self::LOGIN);
    }

    public function testApisAnswer(): void
    {
        $client = self::client();
        $client->request('GET', '/api/nodes_sources', server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseIsSuccessful();

        $client->jsonRequest('POST', '/api/token', ['username' => Persona::EDITOR->username(), 'password' => PersonaStory::TEST_PASSWORD]);
        self::assertResponseIsSuccessful();

        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client->request('GET', '/api/admin/nodes', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseIsSuccessful();
    }

    public function testCustomForm(): void
    {
        $client = self::client();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $customForm = (new CustomForm())->setDisplayName('Headless '.uniqid())->setEmail('team@example.test')->setOpen(true);
        $field = (new CustomFormField())->setCustomForm($customForm);
        $field->setLabel('Nom')->setType(FieldType::STRING_T);
        $em->persist($customForm);
        $em->persist($field);
        $em->flush();
        $id = $customForm->getId();

        $client->request('GET', '/api/custom_forms/'.$id.'/definition');

        self::assertResponseIsSuccessful();
        $definition = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Nom', $definition['properties']['nom']['title'] ?? null);

        $crawler = $client->request('GET', '/custom-form/'.$id);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('main form'));
        $client->request('GET', '/custom-form/'.$id.'/sent');
        self::assertResponseIsSuccessful();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $customForm = $em->find(CustomForm::class, $id);
        self::assertNotNull($customForm);
        $em->remove($customForm);
        $em->flush();
    }

    /**
     * One IP address per client: failed logins are throttled by address too.
     */
    private static function client(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return self::createClient(server: [
            'REMOTE_ADDR' => \sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)),
        ]);
    }

    private static function login(KernelBrowser $client, Persona $persona): void
    {
        self::submit($client, ['username' => $persona->username(), 'password' => PersonaStory::TEST_PASSWORD]);
    }

    /**
     * @param array{username: string, password: string} $credentials
     */
    private static function submit(KernelBrowser $client, array $credentials): Crawler
    {
        return $client->submit($client->request('GET', self::LOGIN)->filter('.content-login form')->form($credentials));
    }

    private static function logs(): TestHandler
    {
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }

    private function createUser(): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('headless_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword(PersonaStory::TEST_PASSWORD);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
