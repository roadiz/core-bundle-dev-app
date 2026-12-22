<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * User writes (UserManager): the user is read as its item (404 unless UserVoter::VIEW), then the service votes and
 * validates. Passwords are write-only, credential changes revoke the personal tokens of the user.
 */
final class UserWritesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string PASSWORD = 'Correct-horse-battery-2026!';
    private const string NEW_PASSWORD = 'Another-staple-battery-2026?';

    private string $token;
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'api-userw-'.substr(md5(uniqid('', true)), 0, 10);
        $this->maxLogId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(User::class)->findAll() as $user) {
            if (str_starts_with($user->getUsername(), $this->token)) {
                $em->remove($user);
            }
        }
        $em->flush();
        $em->getConnection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testCreatesUpdatesAndDeletesWithEtag(): void
    {
        $editors = $this->group('editor');
        $response = $this->send('POST', '/api/admin/users', Persona::ADMIN, [
            'email' => ' '.$this->token.'@example.test ',
            'username' => ' '.$this->token.'-a ',
            'locale' => 'fr',
            'plainPassword' => self::PASSWORD,
            'groups' => [$editors],
        ]);
        self::assertResponseStatusCodeSame(201);
        $created = $response->toArray();
        self::assertSame([$this->token.'-a', $this->token.'@example.test', 'fr', true, [['id' => $editors, 'name' => 'Persona editor']]], [
            $created['username'], $created['email'], $created['locale'], $created['hasPassword'], $created['groups'],
        ]);
        self::assertStringNotContainsString(self::PASSWORD, $response->getContent());
        $uri = '/api/admin/users/'.$created['id'];
        $etag = $this->etag($uri);

        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['firstName' => ' Ada ', 'company' => '', 'locale' => null, 'id' => 0], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        $item = $response->toArray();
        self::assertSame(['Ada', null, null, $created['id']], [$item['firstName'], $item['company'], $item['locale'], $item['id']]);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['lastName' => 'Lovelace'], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        $this->send('PATCH', $uri.'/security', Persona::ADMIN, ['locked' => true, 'expiresAt' => '2040-01-01T00:00:00+00:00']);
        self::assertResponseStatusCodeSame(200);
        $this->send('PATCH', $uri.'/security', Persona::ADMIN, ['enabled' => null, 'expiresAt' => 'never']);
        self::assertSame(['enabled', 'expiresAt'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        self::assertArrayHasKey('hydra:totalItems', $this->send('GET', $uri.'/logs', Persona::ADMIN)->toArray());

        $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->em()->find(User::class, $created['id']));
    }

    public function testServiceAndFormRulesAreViolations(): void
    {
        $this->createUser('used');

        foreach ([
            [['username' => $this->token.'-used', 'email' => $this->token.'-x@example.test'], 'username'],
            [['username' => $this->token.'-x', 'email' => 'not an email'], 'email'],
            [['username' => '  ', 'email' => $this->token.'-x@example.test'], 'username'],
            [['username' => $this->token.'-x', 'email' => $this->token.'-x@example.test', 'locale' => 'de'], 'locale'],
            [['username' => $this->token.'-x', 'email' => $this->token.'-x@example.test', 'plainPassword' => 'short'], 'plainPassword'],
        ] as [$body, $path]) {
            $this->send('POST', '/api/admin/users', Persona::ADMIN, $body);
            self::assertContains($path, array_column(self::assertProblemJson(422)['violations'], 'propertyPath'), json_encode($body, \JSON_THROW_ON_ERROR));
        }
        $this->send('POST', '/api/admin/users', Persona::ADMIN, ['username' => $this->token.'-x', 'email' => $this->token.'-x@example.test', 'groups' => [999999999]]);
        self::assertProblemJson(404);

        // A locale stored outside the form is kept while another property changes.
        $id = $this->createUser('locale');
        $this->em()->getConnection()->executeStatement('UPDATE users SET locale = ? WHERE id = ?', ['de', $id]);
        self::assertSame('de', $this->send('PATCH', '/api/admin/users/'.$id, Persona::ADMIN, ['username' => $this->token.'-locale2'])->toArray()['locale']);

        // Its own account, or the last active superadmin, is never deleted.
        $this->send('DELETE', '/api/admin/users/'.self::persona(Persona::ADMIN)->getId(), Persona::ADMIN);
        self::assertProblemJson(422);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $body = ['username' => $this->token.'-ro', 'email' => $this->token.'-ro@example.test'];
        $this->send('POST', '/api/admin/users', Persona::ADMIN, $body, readOnly: true);
        self::assertProblemJson(403);

        $result = $this->send('POST', '/api/admin/users?dryRun=1', Persona::ADMIN, $body, readOnly: true)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['to' => $this->token.'-ro'], array_intersect_key($result['changes']['users/new/username'], ['to' => 1]));
        self::assertCount(1, $result['warnings']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM users WHERE username = ?', [$this->token.'-ro']));
        self::assertEmailCount(0);

        $id = $this->createUser('kept');
        $this->send('PATCH', '/api/admin/users/'.$id.'/security', Persona::ADMIN, ['enabled' => false], readOnly: true);
        self::assertProblemJson(403);
        $this->send('PATCH', '/api/admin/users/'.$id.'/security?dryRun=1', Persona::ADMIN, ['enabled' => false], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertNotNull($this->em()->find(User::class, $id));
    }

    public function testPasswordsNeverLeak(): void
    {
        $id = $this->createUser('pw', self::PASSWORD);
        $weak = 'weak-'.$this->token;
        $client = self::createClient();
        $client->disableReboot();

        $bodies = [
            $this->send('POST', '/api/admin/users?dryRun=1', Persona::ADMIN, ['username' => $this->token.'-new', 'email' => $this->token.'-new@example.test', 'plainPassword' => self::NEW_PASSWORD], client: $client)->getContent(),
            $this->send('POST', '/api/admin/users', Persona::ADMIN, ['username' => $this->token.'-weak', 'email' => $this->token.'-weak@example.test', 'plainPassword' => $weak], client: $client)->getContent(false),
            $this->send('PATCH', '/api/admin/users/'.$id.'?dryRun=1', Persona::ADMIN, ['plainPassword' => self::NEW_PASSWORD], client: $client)->getContent(),
            $this->send('PATCH', '/api/admin/users/'.$id, Persona::ADMIN, ['plainPassword' => $weak], client: $client)->getContent(false),
            $this->send('PATCH', '/api/admin/users/'.$id, Persona::ADMIN, ['plainPassword' => 123456789012345], client: $client)->getContent(false),
            $this->send('PATCH', '/api/admin/users/'.$id, Persona::ADMIN, ['plainPassword' => self::NEW_PASSWORD], client: $client)->getContent(),
        ];
        $all = implode("\n", $bodies);
        foreach ([self::PASSWORD, self::NEW_PASSWORD, $weak, '123456789012345'] as $secret) {
            self::assertStringNotContainsString($secret, $all);
        }
        self::assertStringContainsString('"users\/'.$id.'\/password":{"from":null,"to":null}', $bodies[2]);

        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertNotEmpty($handler->getRecords());
        $formatter = new LineFormatter(null, null, true, true, true);
        $logs = implode("\n", array_map(fn ($record) => $formatter->format($record), $handler->getRecords()));
        foreach ([self::PASSWORD, self::NEW_PASSWORD, $weak, '123456789012345'] as $secret) {
            self::assertStringNotContainsString($secret, $logs);
        }
    }

    public function testCredentialChangesRevokeTokensAndNeedTheCurrentPassword(): void
    {
        $id = $this->createUser('owner', self::PASSWORD);
        $secret = $this->issueToken($id);

        // Its own account: details freely, credentials with the current password.
        $this->send('PATCH', '/api/admin/users/'.$id, $secret, ['publicName' => 'Owner']);
        self::assertResponseStatusCodeSame(200);
        $this->send('PATCH', '/api/admin/users/'.$id, $secret, ['email' => $this->token.'-new@example.test']);
        self::assertSame(['currentPassword'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', '/api/admin/users/'.$id, $secret, ['email' => $this->token.'-new@example.test', 'currentPassword' => 'wrong']);
        self::assertSame(['currentPassword'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', '/api/admin/users/'.$id, $secret, ['email' => $this->token.'-new@example.test', 'currentPassword' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', '/api/admin/me', $secret);
        self::assertResponseStatusCodeSame(401);

        // By an administrator: password, then disabling.
        $secret = $this->issueToken($id);
        $this->send('PATCH', '/api/admin/users/'.$id, Persona::ADMIN, ['plainPassword' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', '/api/admin/me', $secret);
        self::assertResponseStatusCodeSame(401);

        $secret = $this->issueToken($id);
        $this->send('PATCH', '/api/admin/users/'.$id.'/security', Persona::ADMIN, ['enabled' => false]);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', '/api/admin/me', $secret);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * An account without password (single sign-on) has nothing to prove its owner: its credentials only change from the
     * back-office, after a recent login.
     */
    public function testOwnAccountWithoutPasswordKeepsItsCredentials(): void
    {
        $id = $this->createUser('sso', '');
        $uri = '/api/admin/users/'.$id;

        foreach ([true, false] as $administration) {
            $secret = $this->issueToken($id, administration: $administration);
            foreach ([
                ['plainPassword' => self::NEW_PASSWORD],
                ['email' => $this->token.'-new@example.test'],
                ['username' => $this->token.'-renamed'],
                ['plainPassword' => self::NEW_PASSWORD, 'currentPassword' => 'anything'],
            ] as $body) {
                foreach ([$uri, $uri.'?dryRun=1'] as $target) {
                    $this->send('PATCH', $target, $secret, $body);
                    $violations = self::assertProblemJson(422)['violations'];
                    self::assertSame(['currentPassword'], array_column($violations, 'propertyPath'));
                    self::assertStringContainsString('back-office', $violations[0]['message']);
                }
                $this->send('POST', '/api/admin/batch', $secret, ['operations' => [['method' => 'PATCH', 'path' => $uri, 'body' => $body]]]);
                self::assertProblemJson(422);
            }
            // The rest of the account stays editable.
            $this->send('PATCH', $uri, $secret, ['publicName' => 'Owner', 'locale' => 'fr']);
            self::assertResponseStatusCodeSame(200);
        }

        $this->em()->clear();
        $user = $this->em()->find(User::class, $id);
        self::assertSame(['', $this->token.'-sso', $this->token.'-sso@example.test'], [$user?->getPassword(), $user?->getUsername(), $user?->getEmail()]);

        // A user manager still sets the password of another account.
        $this->send('PATCH', $uri, Persona::ADMIN, ['plainPassword' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * A dry run only tells that the current password is required: it never compares the given one.
     */
    public function testDryRunNeverChecksTheCurrentPassword(): void
    {
        $id = $this->createUser('dry', self::PASSWORD);
        $uri = '/api/admin/users/'.$id.'?dryRun=1';
        $secret = $this->issueToken($id, readOnly: true);

        $this->send('PATCH', $uri, $secret, ['email' => $this->token.'-new@example.test']);
        self::assertSame(['currentPassword'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $answers = [];
        foreach (['wrong', self::PASSWORD] as $password) {
            $answers[] = $this->send('PATCH', $uri, $secret, ['email' => $this->token.'-new@example.test', 'currentPassword' => $password])->toArray();
            $answers[] = $this->send('POST', '/api/admin/batch?dryRun=1', $secret, ['operations' => [
                ['method' => 'PATCH', 'path' => '/api/admin/users/'.$id, 'body' => ['email' => $this->token.'-new@example.test', 'currentPassword' => $password]],
            ]])->toArray();
        }
        self::assertSame([$answers[0], $answers[1]], [$answers[2], $answers[3]]);

        $this->em()->clear();
        self::assertSame($this->token.'-dry@example.test', $this->em()->find(User::class, $id)?->getEmail());
    }

    /**
     * Failed attempts share the budget of the token pages (`current_password`, 5 per 15 minutes and user), are logged,
     * and a success resets it.
     */
    public function testCurrentPasswordAttemptsAreLimited(): void
    {
        $id = $this->createUser('limited', self::PASSWORD);
        $uri = '/api/admin/users/'.$id;
        $secret = $this->issueToken($id);
        $body = fn (string $password): array => ['username' => $this->token.'-limited', 'plainPassword' => self::NEW_PASSWORD, 'currentPassword' => $password];
        $batch = fn (string $password): array => ['operations' => [['method' => 'PATCH', 'path' => $uri, 'body' => $body($password)]]];

        for ($i = 0; $i < 4; ++$i) {
            $this->send('PATCH', $uri, $secret, $body('wrong-'.$i));
            self::assertProblemJson(422);
        }
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasWarningThatContains($this->token.'-limited'));
        self::assertStringNotContainsString('wrong-3', implode("\n", array_map(fn ($record) => $record->message.json_encode($record->context), $handler->getRecords())));

        // The right password resets the budget.
        $this->send('PATCH', $uri, $secret, ['plainPassword' => self::PASSWORD, 'currentPassword' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
        $secret = $this->issueToken($id);
        for ($i = 0; $i < 5; ++$i) {
            $this->send(0 === $i % 2 ? 'PATCH' : 'POST', 0 === $i % 2 ? $uri : '/api/admin/batch', $secret, 0 === $i % 2 ? $body('wrong') : $batch('wrong'));
            self::assertProblemJson(422);
        }

        // Even the right password, once the limit is reached.
        foreach ([['PATCH', $uri, $body(self::PASSWORD)], ['POST', '/api/admin/batch', $batch(self::PASSWORD)]] as [$method, $target, $sent]) {
            $response = $this->send($method, $target, $secret, $sent);
            self::assertProblemJson(429);
            self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0), $target);
        }
        // Changes that need no password are not limited.
        $this->send('PATCH', $uri, $secret, ['locale' => 'fr']);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * A given password is always a change: the rest of a batch goes the same way whether it equals the stored one.
     */
    public function testGivenPasswordAlwaysRevokesTokens(): void
    {
        $id = $this->createUser('same', self::PASSWORD);
        $answers = [];
        foreach ([self::PASSWORD, self::NEW_PASSWORD] as $password) {
            $this->issueToken($id);
            $token = (int) $this->em()->getConnection()->fetchOne('SELECT MAX(id) FROM api_tokens WHERE user_id = ?', [$id]);
            $this->send('POST', '/api/admin/batch', Persona::SUPERADMIN, ['operations' => [
                ['method' => 'PATCH', 'path' => '/api/admin/users/'.$id, 'body' => ['plainPassword' => $password]],
                ['method' => 'DELETE', 'path' => '/api/admin/users/'.$id.'/tokens/'.$token],
            ]]);
            $problem = self::assertProblemJson(404);
            unset($problem['trace']);
            $answers[] = $problem;
        }
        self::assertSame($answers[0], $answers[1]);

        $secret = $this->issueToken($id);
        $this->send('PATCH', '/api/admin/users/'.$id, Persona::ADMIN, ['plainPassword' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', '/api/admin/me', $secret);
        self::assertResponseStatusCodeSame(401);
    }

    public function testNoEscalation(): void
    {
        $superadmin = (int) self::persona(Persona::SUPERADMIN)->getId();
        $admin = (int) self::persona(Persona::ADMIN)->getId();
        $plain = $this->createUser('plain');

        // A superadmin is not even viewable to an administrator.
        $this->send('PATCH', '/api/admin/users/'.$superadmin, Persona::ADMIN, ['firstName' => 'x']);
        self::assertProblemJson(404);
        $this->send('PATCH', '/api/admin/users/'.$superadmin.'/security', Persona::ADMIN, ['enabled' => false]);
        self::assertProblemJson(404);
        // A user holding roles the manager lacks is viewable, not editable.
        $this->send('PATCH', '/api/admin/users/'.$admin, Persona::USER_MANAGER, ['firstName' => 'x']);
        self::assertProblemJson(403);
        $this->send('PATCH', '/api/admin/users/'.$admin.'/security', Persona::USER_MANAGER, ['locked' => true]);
        self::assertProblemJson(403);
        // A group reaching roles the manager lacks is not given.
        $this->send('POST', '/api/admin/users', Persona::USER_MANAGER, ['username' => $this->token.'-x', 'email' => $this->token.'-x@example.test', 'groups' => [$this->group('admin')]]);
        self::assertProblemJson(403);
        // Its own account state needs a superadmin; deleting users needs ROLE_ACCESS_USERS_DELETE.
        $this->send('PATCH', '/api/admin/users/'.$admin.'/security', Persona::ADMIN, ['expiresAt' => '2040-01-01T00:00:00+00:00']);
        self::assertProblemJson(403);
        $this->send('DELETE', '/api/admin/users/'.$plain, Persona::USER_MANAGER);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/users', Persona::EDITOR, ['username' => $this->token.'-x', 'email' => $this->token.'-x@example.test']);
        self::assertProblemJson(403);

        // A chrooted manager creates users inside its chroot, invited by email.
        $this->send('POST', '/api/admin/users', Persona::USER_MANAGER_CHROOTED, ['username' => $this->token.'-c', 'email' => $this->token.'-c@example.test', 'plainPassword' => self::PASSWORD]);
        self::assertSame(['plainPassword'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $created = $this->send('POST', '/api/admin/users', Persona::USER_MANAGER_CHROOTED, ['username' => $this->token.'-c', 'email' => $this->token.'-c@example.test'])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame([PersonaStory::CHROOT_NODE_NAME, false], [$created['chroot']['nodeName'] ?? null, $created['hasPassword']]);
        self::assertEmailCount(1);
    }

    public function testTokenWithoutAdministrationManagesNoUser(): void
    {
        $plain = $this->createUser('plain');
        $admin = (int) self::persona(Persona::ADMIN)->getId();
        $secret = self::personaApiToken(Persona::ADMIN, administration: false)['secret'];

        $this->send('POST', '/api/admin/users', $secret, ['username' => $this->token.'-x', 'email' => $this->token.'-x@example.test']);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/users?dryRun=1', $secret, ['username' => $this->token.'-x', 'email' => $this->token.'-x@example.test']);
        self::assertProblemJson(403);
        // Other users are not viewable (ROLE_ACCESS_USERS is never granted).
        $this->send('PATCH', '/api/admin/users/'.$plain, $secret, ['firstName' => 'x']);
        self::assertProblemJson(404);
        $this->send('PATCH', '/api/admin/users/'.$plain.'/security', $secret, ['enabled' => false]);
        self::assertProblemJson(404);
        $this->send('DELETE', '/api/admin/users/'.$plain, $secret);
        self::assertProblemJson(404);
        $this->send('PATCH', '/api/admin/users/'.$admin.'/security', $secret, ['locked' => true]);
        self::assertProblemJson(403);
        self::assertTrue($this->em()->find(User::class, $plain)?->isEnabled());
    }

    public function testBatchCreatesAndCompletesAUser(): void
    {
        $result = $this->send('POST', '/api/admin/batch', Persona::ADMIN, ['operations' => [
            ['method' => 'POST', 'path' => '/api/admin/users', 'body' => ['username' => $this->token.'-b', 'email' => $this->token.'-b@example.test', 'plainPassword' => self::PASSWORD]],
            ['method' => 'PATCH', 'path' => '/api/admin/users/{{0.id}}', 'body' => ['firstName' => 'Grace', 'lastName' => 'Hopper']],
        ]])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame([201, 200], array_column($result['results'], 'status'));
        self::assertSame('Hopper', $result['results'][1]['body']['lastName']);
    }

    /**
     * @param Persona|string        $persona a persona, or a personal token secret
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona|string $persona, array $body = [], array $headers = [], bool $readOnly = false, mixed $client = null): ResponseInterface
    {
        $this->em()->clear();
        $options = [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/ld+json', ...$headers],
        ];
        if (!\in_array($method, ['GET', 'DELETE'], true)) {
            $options['body'] = json_encode((object) $body, \JSON_THROW_ON_ERROR);
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return ($client ?? self::createClient())->request($method, $uri, $options);
    }

    /**
     * @return string personal token secret of the user, issued by the current kernel
     */
    private function issueToken(int $id, bool $readOnly = false, bool $administration = true): string
    {
        $this->em()->clear();
        $user = $this->em()->find(User::class, $id);
        self::assertInstanceOf(User::class, $user);

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'user writes test', ApiTokenOrigin::CONSOLE, $readOnly, administration: $administration)['secret'];
    }

    private function etag(string $uri): string
    {
        $response = $this->send('GET', $uri, Persona::ADMIN);
        self::assertResponseIsSuccessful();

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function group(string $persona): int
    {
        $group = $this->em()->getRepository(Group::class)->findOneBy(['name' => 'Persona '.$persona]);
        self::assertInstanceOf(Group::class, $group);

        return (int) $group->getId();
    }

    private function createUser(string $name, ?string $password = null): int
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'-'.$name);
        $user->setEmail($user->getUsername().'@example.test');
        if (null !== $password && '' !== $password) {
            $user->setPlainPassword($password);
        } else {
            // Empty: an account without password (single sign-on).
            $user->setPassword($password ?? 'not-used');
        }
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setChroot(null);
        $em->persist($user);
        $em->flush();

        return (int) $user->getId();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
