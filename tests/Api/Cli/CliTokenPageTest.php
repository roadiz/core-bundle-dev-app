<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Message\ApiTokenIssuedMessage;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;

/**
 * `/rz-admin/cli/tokens`: personal token shown once, for a client without local browser. Same
 * guards as the authorization page, plus the password typed again (or, for an account without
 * password, a login of less than 5 minutes) and a single-use form.
 */
final class CliTokenPageTest extends WebTestCase
{
    use PersonaClientTrait;
    use Factories;

    private const string URI = '/rz-admin/cli/tokens';

    /**
     * @param array<string, string> $values
     */
    private static function submit(KernelBrowser $client, Crawler $crawler, array $values = []): Crawler
    {
        return $client->submit($crawler->filter('.content-cli-tokens form')->form([
            'name' => 'agent',
            'password' => PersonaStory::TEST_PASSWORD,
            ...$values,
        ]));
    }

    private static function tokenCount(User $user): int
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)->count(['user' => $user->getId()]);
    }

    private static function error(Crawler $crawler): string
    {
        return trim($crawler->filter('.content-cli-tokens .uk-alert-danger')->text(''));
    }

    public function testTokenIsShownOnceAndOwnerNotified(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);

        $crawler = $client->request('GET', self::URI);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertResponseHeaderSame('content-security-policy', "frame-ancestors 'none'");
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
        self::assertCount(1, $crawler->filter('input[name=password]'));

        $form = $crawler->filter('.content-cli-tokens form')->form([
            'name' => 'agent',
            'password' => PersonaStory::TEST_PASSWORD,
            'expires_in' => '5',
        ]);
        $form['read_only']->tick();
        $crawler = $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        $secret = $crawler->filter('.api-token-secret')->text();
        self::assertMatchesRegularExpression('/^rzp_[0-9a-f]{64}$/', $secret);
        $token = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)->findOneBy(['secretHash' => ApiTokenIssuer::hashSecret($secret)]);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertSame(ApiTokenOrigin::BACKOFFICE, $token->getCreatedFrom());
        self::assertSame('agent', $token->getName());
        self::assertTrue($token->isReadOnly());
        self::assertTrue($token->hasAdministration());
        self::assertEqualsWithDelta((new \DateTimeImmutable('+5 days'))->getTimestamp(), $token->getExpiresAt()->getTimestamp(), 60);

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = array_values(array_filter(
            array_map(fn ($envelope) => $envelope->getMessage(), iterator_to_array($transport->getSent())),
            fn (object $message) => $message instanceof ApiTokenIssuedMessage,
        ));
        self::assertCount(1, $messages);
        self::assertSame($token->getId(), $messages[0]->getTokenId());

        // Never shown again.
        $client->request('GET', self::URI);
        self::assertStringNotContainsString($secret, (string) $client->getResponse()->getContent());
    }

    public function testTokenWithoutAdministration(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);
        $crawler = $client->request('GET', self::URI);

        $form = $crawler->filter('.content-cli-tokens form')->form(['name' => 'agent', 'password' => PersonaStory::TEST_PASSWORD]);
        $form['administration']->tick();
        $crawler = $client->submit($form);

        self::assertResponseIsSuccessful();
        $token = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)
            ->findOneBy(['secretHash' => ApiTokenIssuer::hashSecret($crawler->filter('.api-token-secret')->text())]);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertFalse($token->hasAdministration());
    }

    public function testSubmittingTheFormAgainIssuesNothing(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);
        $crawler = $client->request('GET', self::URI);
        $form = $crawler->filter('.content-cli-tokens form')->form(['name' => 'agent', 'password' => PersonaStory::TEST_PASSWORD]);

        $client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertSame(1, self::tokenCount($user));

        $client->submit($form);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(1, self::tokenCount($user));
    }

    public function testCsrfTokenIsRequired(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);

        $client->request('POST', self::URI, ['name' => 'agent', 'password' => PersonaStory::TEST_PASSWORD, 'expires_in' => '30']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, self::tokenCount($user));
    }

    public function testPasswordIsRequiredAndThrottled(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);

        $crawler = $client->request('GET', self::URI);
        $crawler = self::submit($client, $crawler, ['password' => '']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotSame('', self::error($crawler));
        for ($i = 0; $i < 4; ++$i) {
            $crawler = self::submit($client, $crawler, ['password' => 'wrong-password']);
            self::assertResponseStatusCodeSame(403);
        }

        // Even the right password, once the limit is reached.
        self::submit($client, $crawler);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, self::tokenCount($user));
    }

    public function testInvalidLifetimeIsRejected(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);

        $crawler = $client->request('GET', self::URI);
        self::submit($client, $crawler, ['expires_in' => '91']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, self::tokenCount($user));
    }

    public function testAccountWithoutPasswordNeedsAVeryRecentLogin(): void
    {
        $client = self::createClient();
        $user = $this->createUser(withPassword: false);
        self::assertSame('', $user->getPassword());

        // Less than 15 minutes: the page opens, but more than 5 minutes: no token.
        self::loginRecently($client, $user, time() - 6 * 60);
        $crawler = $client->request('GET', self::URI);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name=password]'));
        $client->submit($crawler->filter('.content-cli-tokens form')->form(['name' => 'agent']));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, self::tokenCount($user));

        self::loginRecently($client, $user);
        $crawler = $client->request('GET', self::URI);
        $client->submit($crawler->filter('.content-cli-tokens form')->form(['name' => 'agent']));
        self::assertResponseIsSuccessful();
        self::assertSame(1, self::tokenCount($user));
    }

    public function testStaleSessionMustLogInAgain(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR), time() - 3600);

        $crawler = $client->request('GET', self::URI);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name=password]'));
        self::assertCount(1, $crawler->filter('.content-cli-reauthenticate form'));
    }

    private function createUser(bool $withPassword = true): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('cli_page_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        if ($withPassword) {
            $user->setPlainPassword(PersonaStory::TEST_PASSWORD);
        }
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
