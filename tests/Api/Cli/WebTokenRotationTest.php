<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\ApiBundle\Controller\CliTokenRotateController;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Message\ApiTokenIssuedMessage;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\ApiBundle\Token\ApiTokenRotator;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/cli/token/rotate`: a browser application exchanges its token for a new one of the same session, the former
 * one being accepted for 30 seconds more (ApiTokenRotator).
 */
final class WebTokenRotationTest extends WebTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use Factories;

    private const string ROTATE = '/api/cli/token/rotate';
    private const string TOKENS = '/api/admin/me/tokens';
    private const string ORIGIN = 'https://admin.example.test';

    private KernelBrowser $client;
    private User $user;
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->maxLogId = (int) self::connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
        $this->user = new User();
        $this->user->setUsername('web_rotation_'.bin2hex(random_bytes(4)));
        $this->user->setEmail($this->user->getUsername().'@example.test');
        $this->user->setUserRoles(['ROLE_BACKEND_USER']);
        $this->user->setPlainPassword('Old-password-2026!');
        self::em()->persist($this->user);
        self::em()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::connection()->executeStatement('DELETE FROM users WHERE id = ?', [$this->user->getId()]);
        self::connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);
        parent::tearDown();
    }

    public function testRotationReplacesTheToken(): void
    {
        $old = $this->issue();
        $oldRow = $this->row($old);

        $data = $this->rotate($old);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertResponseHeaderSame('access-control-allow-origin', self::ORIGIN);
        self::assertSame(['token', 'id', 'name', 'readOnly', 'administration', 'createdFrom', 'expiresAt', 'sessionExpiresAt'], array_keys($data));
        self::assertMatchesRegularExpression('/^rzp_[0-9a-f]{64}$/', $data['token']);
        self::assertNotSame($old, $data['token']);
        self::assertSame('web', $data['createdFrom']);
        self::assertEqualsWithDelta(time() + 15 * 60, strtotime($data['expiresAt']), 60);

        $row = $this->row($data['token']);
        foreach (['user_id', 'name', 'family', 'session_expires_at', 'created_at'] as $kept) {
            self::assertSame($oldRow[$kept], $row[$kept], $kept);
        }
        self::assertNotNull($row['last_used_at']);
        // Both work during the grace period, only the new one later.
        $this->assertStatus($old, 200);
        $this->assertStatus($data['token'], 200);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function scopeProvider(): iterable
    {
        yield 'read-only' => [true, true];
        yield 'no administration' => [false, false];
        yield 'both' => [true, false];
    }

    /**
     * @dataProvider scopeProvider
     */
    public function testRotationNeverRaisesTheScope(bool $readOnly, bool $administration): void
    {
        $secret = $this->issue($readOnly, $administration, $this->persona(Persona::SUPERADMIN));
        foreach (range(1, 2) as $ignored) {
            // The request asks for more: nothing is negotiable.
            $data = $this->rotate($secret, [
                'readOnly' => false, 'read_only' => '0', 'administration' => true, 'name' => 'other', 'expiresIn' => 90,
                'expires_in' => '90', 'sessionExpiresAt' => '2099-01-01T00:00:00+00:00', 'token' => 'x',
            ]);
            self::assertResponseStatusCodeSame(201);
            self::assertSame([$readOnly, $administration, 'Back-office'], [$data['readOnly'], $data['administration'], $data['name']]);
            $secret = $data['token'];
        }

        $me = $this->request('GET', '/api/admin/me', $secret);
        self::assertSame([$readOnly, $administration], [$me['token']['readOnly'], $me['token']['administration']]);
        self::assertSame($data['sessionExpiresAt'], $me['token']['sessionExpiresAt']);
        self::assertSame($administration, \in_array('ROLE_SUPERADMIN', $me['roles'], true));
        if ($readOnly) {
            $this->request('PUT', '/api/admin/me/preferences', $secret);
            self::assertResponseStatusCodeSame(403);
        }
        $this->revokeAllOf(Persona::SUPERADMIN);
    }

    public function testRotationNeverExtendsTheSession(): void
    {
        $end = new \DateTimeImmutable('+10 minutes');
        $secret = $this->issue(sessionExpiresAt: $end);
        foreach (range(1, 3) as $ignored) {
            $data = $this->rotate($secret);
            self::assertSame($end->format(\DATE_ATOM), $data['expiresAt']);
            self::assertSame($end->format(\DATE_ATOM), $data['sessionExpiresAt']);
            $secret = $data['token'];
        }

        $this->update($secret, ['expires_at' => '-1 second', 'session_expires_at' => '-1 second']);
        $this->assertCannotRotate($secret);
        $this->assertStatus($secret, 401);
    }

    /**
     * Two tabs, or a response lost by the network: same new token, no second current token.
     */
    public function testRotatingAgainDuringTheGracePeriodGivesTheSameToken(): void
    {
        $old = $this->issue();
        $first = $this->rotate($old);
        $second = $this->rotate($old);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($first, $second);
        self::assertCount(2, $this->family($old));

        // The successor was rotated meanwhile: the late tab still joins the session.
        $third = $this->rotate($first['token']);
        self::assertSame($first['token'], $this->rotate($old)['token']);
        self::assertSame($third['token'], $this->rotate($first['token'])['token']);
        self::assertCount(3, $this->family($old));
        self::assertCount(1, $this->currents($old));
    }

    /**
     * Real concurrency: processes rotating the same token at once all get the same new token.
     *
     * @requires extension pcntl
     */
    public function testSimultaneousRotationsDoNotForkTheSession(): void
    {
        $old = $this->issue();

        $results = $this->concurrently(array_fill(0, 4, static fn (): string => self::getContainer()->get(ApiTokenRotator::class)->rotate($old)['secret'] ?? 'refused'));

        self::assertCount(1, array_unique($results), implode("\n", $results));
        self::assertStringStartsWith('rzp_', $results[0]);
        self::assertCount(2, $this->family($old));
        $this->assertStatus($results[0], 200);
    }

    /**
     * Whatever the order, a rotation running along with a logout leaves no valid token, and none of them fails.
     *
     * @requires extension pcntl
     */
    public function testNoTokenOutlivesARevocationSimultaneousWithARotation(): void
    {
        $first = $this->issue();
        $second = $this->rotate($first)['token'];
        $current = $this->rotate($second)['token'];
        $id = (int) $this->row($current)['id'];
        $rotate = static fn (): string => null === self::getContainer()->get(ApiTokenRotator::class)->rotate($current) ? 'refused' : 'rotated';
        $revoke = static function () use ($id): string {
            $token = self::em()->find(ApiToken::class, $id);
            self::assertInstanceOf(ApiToken::class, $token);
            self::getContainer()->get(ApiTokenRepository::class)->revokeSession($token);

            return 'revoked';
        };

        $results = $this->concurrently([$rotate, $revoke, $rotate, $revoke, $rotate]);

        self::assertSame([], array_diff($results, ['refused', 'rotated', 'revoked']));
        self::assertSame([], array_filter($this->family($first), static fn (array $row) => null === $row['revoked_at']));
    }

    /**
     * Runs each operation at the same time, in its own process and kernel.
     *
     * @param list<\Closure(): string> $operations
     *
     * @return list<string> what each operation returned, or its exception
     */
    private function concurrently(array $operations): array
    {
        $file = tempnam(sys_get_temp_dir(), 'rotation');
        self::assertIsString($file);
        self::connection()->close();
        self::ensureKernelShutdown();

        $start = microtime(true) + 3;
        $pids = [];
        foreach ($operations as $i => $operation) {
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid);
            if (0 === $pid) {
                try {
                    self::bootKernel();
                    self::connection()->fetchOne('SELECT 1');
                    time_sleep_until($start);
                    $result = $operation();
                } catch (\Throwable $exception) {
                    $result = $exception::class.' '.$exception->getMessage();
                }
                file_put_contents($file.'.'.$i, $result);
                // Never returns to PHPUnit, nor runs its shutdown functions.
                posix_kill((int) getmypid(), \SIGKILL);
            }
            $pids[] = $pid;
        }
        $results = [];
        foreach ($pids as $i => $pid) {
            pcntl_waitpid($pid, $status);
            $results[] = (string) file_get_contents($file.'.'.$i);
            unlink($file.'.'.$i);
        }
        unlink($file);
        $this->client = self::createClient();

        return $results;
    }

    public function testRotationWaitsForTheRowLock(): void
    {
        $old = $this->issue();
        $rotator = self::getContainer()->get(ApiTokenRotator::class);
        $other = DriverManager::getConnection(self::connection()->getParams());
        $other->beginTransaction();
        $other->fetchOne('SELECT id FROM api_tokens WHERE secret_hash = ? FOR UPDATE', [ApiTokenIssuer::hashSecret($old)]);
        self::connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $rotator->rotate($old);
            self::fail('The rotation must wait for the lock of the row.');
        } catch (LockWaitTimeoutException) {
        } finally {
            $other->rollBack();
            $other->close();
        }
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        self::assertCount(1, $this->family($old));
        // The failed rotation left the token as it was.
        $this->rotate($old);
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function replayProvider(): iterable
    {
        yield 'on the admin API' => [false];
        yield 'on the rotation' => [true];
    }

    /**
     * @dataProvider replayProvider
     */
    public function testReplayAfterTheGracePeriodRevokesTheSession(bool $rotation): void
    {
        $this->client->disableReboot();
        $old = $this->issue();
        $otherSession = $this->issue();
        $second = $this->rotate($old)['token'];
        $current = $this->rotate($second)['token'];
        // The oldest token of the session, long expired itself.
        $this->update($old, ['rotated_at' => '-31 seconds', 'expires_at' => '-1 minute']);
        self::em()->clear();

        $rotation ? $this->assertCannotRotate($old) : $this->assertStatus($old, 401);
        // Of this request only: the log handler is reset before each one.
        self::assertCount(1, $this->replayLogs());

        foreach ([$second, $current] as $secret) {
            $this->assertStatus($secret, 401);
            $this->assertCannotRotate($secret);
            self::assertSame([], $this->replayLogs(), 'logged once');
        }
        self::assertSame([], $this->currents($old));
        $this->assertStatus($otherSession, 200);
    }

    /**
     * An old tab opened the next day is not an attack.
     */
    public function testReplayInAFinishedSessionIsNotLogged(): void
    {
        $this->client->disableReboot();
        $old = $this->issue();
        $current = $this->rotate($old)['token'];
        $this->update($old, ['rotated_at' => '-9 hours', 'expires_at' => '-9 hours']);
        $this->update($current, ['expires_at' => '-1 hour']);
        self::em()->clear();

        $this->assertStatus($old, 401);
        self::assertSame([], $this->replayLogs());
        $this->assertCannotRotate($old);
        self::assertSame([], $this->replayLogs());
    }

    public function testExpiredTokenCannotBeRotated(): void
    {
        $secret = $this->issue();
        $this->update($secret, ['expires_at' => '-1 second']);

        $this->assertCannotRotate($secret);
        self::assertCount(1, $this->family($secret));
    }

    public function testExpiredTokenCannotBeRotatedDuringTheGracePeriod(): void
    {
        $old = $this->issue();
        $this->rotate($old);
        $this->update($old, ['expires_at' => '-1 second']);

        $this->assertCannotRotate($old);
        $this->assertStatus($old, 401);
    }

    /**
     * @return iterable<string, array{array<string, int|string>}>
     */
    public static function accountProvider(): iterable
    {
        // Written in SQL, without the revocation of the tokens: the account itself is checked.
        yield 'disabled' => [['enabled' => 0]];
        yield 'locked' => [['locked' => 1]];
        yield 'expired' => [['expires_at' => '2020-01-01 00:00:00']];
        yield 'expired credentials' => [['credentials_expires_at' => '2020-01-01 00:00:00']];
        yield 'no longer in the back-office' => [['user_roles' => '[]']];
    }

    /**
     * @param array<string, int|string> $changes
     *
     * @dataProvider accountProvider
     */
    public function testRefusedAccountCannotRotate(array $changes): void
    {
        $old = $this->issue();
        $current = $this->rotate($old)['token'];
        self::connection()->update('users', $changes, ['id' => $this->user->getId()]);

        $this->assertCannotRotate($current);
        // Nor get the successor of a token in its grace period.
        $this->assertCannotRotate($old);
        self::assertCount(2, $this->family($old));
    }

    public function testDeletedUserCannotRotate(): void
    {
        $secret = $this->issue();
        self::connection()->executeStatement('DELETE FROM users WHERE id = ?', [$this->user->getId()]);

        $this->assertCannotRotate($secret);
    }

    public function testCredentialChangeRevokesTheWholeSession(): void
    {
        $old = $this->issue();
        $current = $this->rotate($old)['token'];
        $user = self::em()->find(User::class, $this->user->getId());
        self::assertInstanceOf(User::class, $user);
        $user->setPlainPassword('New-password-2026!');
        self::em()->flush();

        foreach ([$old, $current] as $secret) {
            $this->assertStatus($secret, 401);
            $this->assertCannotRotate($secret);
        }
    }

    /**
     * @return iterable<string, array{ApiTokenOrigin}>
     */
    public static function otherOriginProvider(): iterable
    {
        foreach (ApiTokenOrigin::cases() as $origin) {
            // A web token without session was issued before rotations existed.
            yield $origin->value => [$origin];
        }
    }

    /**
     * @dataProvider otherOriginProvider
     */
    public function testTokenWithoutSessionIsRefused(ApiTokenOrigin $origin): void
    {
        $secret = self::getContainer()->get(ApiTokenIssuer::class)->issue($this->user, 'other', $origin)['secret'];

        $data = $this->rotate($secret);
        self::assertResponseStatusCodeSame(403);
        self::assertArrayNotHasKey('token', $data);
        self::assertNull($this->row($secret)['rotated_at']);
        // Still valid.
        $this->assertStatus($secret, 200);
    }

    public function testInvalidCredentials(): void
    {
        $this->assertCannotRotate(null);
        $this->assertCannotRotate('rzp_'.bin2hex(random_bytes(32)));
        $this->assertCannotRotate(self::personaJwt(Persona::EDITOR));
        // Only the header: a URL or a body ends in logs.
        $secret = $this->issue();
        $this->client->request('POST', self::ROTATE.'?access_token='.$secret, ['access_token' => $secret], server: ['REMOTE_ADDR' => self::ip()]);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', self::ROTATE, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseStatusCodeSame(405);
        self::assertNull($this->row($secret)['rotated_at']);
    }

    public function testOtherOriginGetsNoCorsHeader(): void
    {
        $this->client->request('POST', self::ROTATE, server: ['REMOTE_ADDR' => self::ip(), 'HTTP_ORIGIN' => 'https://evil.example.test', 'HTTP_AUTHORIZATION' => 'Bearer x']);

        self::assertResponseNotHasHeader('access-control-allow-origin');
    }

    public function testDisabledRotationIsRefused(): void
    {
        $secret = $this->issue();
        $controller = new CliTokenRotateController(self::getContainer()->get(ApiTokenRotator::class), false);

        $response = $controller(Request::create(self::ROTATE, 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]));

        self::assertSame(403, $response->getStatusCode());
        self::assertNull($this->row($secret)['rotated_at']);
    }

    public function testRotationIsRateLimitedPerIp(): void
    {
        $ip = self::ip();
        $factory = self::getContainer()->get('limiter.'.CliTokenRotateController::LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        self::assertTrue($factory->create('ip_'.$ip)->consume(30)->isAccepted());
        $secret = $this->issue();

        $this->rotate($secret, ip: $ip);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('retry-after');
        self::assertResponseHeaderSame('access-control-allow-origin', self::ORIGIN);
        self::assertNull($this->row($secret)['rotated_at']);
    }

    /**
     * One line per session; any of its ids, the grace period included, revokes all of it.
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function revocationProvider(): iterable
    {
        yield 'own, current id' => [false, false];
        yield 'own, former id' => [false, true];
        yield 'superadmin, current id' => [true, false];
        yield 'superadmin, former id' => [true, true];
    }

    /**
     * @dataProvider revocationProvider
     */
    public function testListingShowsOneSessionAndRevokesIt(bool $superAdmin, bool $formerId): void
    {
        $old = $this->issue();
        $oldId = (int) $this->row($old)['id'];
        $base = $superAdmin ? '/api/admin/users/'.$this->user->getId().'/tokens' : self::TOKENS;
        $credential = $superAdmin ? self::personaApiToken(Persona::SUPERADMIN)['secret'] : $old;
        $this->request('GET', $base.'/'.$oldId, $credential);
        $etag = (string) $this->client->getResponse()->headers->get('etag');

        $second = $this->rotate($old)['token'];
        $current = $this->rotate($second);

        $members = $this->request('GET', $base, $credential)['hydra:member'];
        self::assertSame([$current['id']], array_column($members, 'id'));
        if (!$superAdmin) {
            // Read with the first token, in its grace period.
            self::assertTrue($members[0]['current']);
        }
        $id = $formerId ? $oldId : $current['id'];
        self::assertSame($current['id'], $this->request('GET', $base.'/'.$id, $credential)['id']);

        // Read before the rotations: they are no write of the token.
        $this->client->request('DELETE', $base.'/'.$id, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$credential, 'HTTP_IF_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(204);
        foreach ([$old, $second, $current['token']] as $secret) {
            $this->assertStatus($secret, 401);
            $this->assertCannotRotate($secret);
        }
    }

    /**
     * Logout of a read-only client whose token has just been replaced: its session only.
     */
    public function testReadOnlyTokenRevokesItsSessionOnly(): void
    {
        $old = $this->issue(readOnly: true);
        $other = $this->issue();
        $current = $this->rotate($old);

        $this->request('DELETE', self::TOKENS.'/'.$this->row($other)['id'], $old);
        self::assertResponseStatusCodeSame(403);
        $this->request('DELETE', self::TOKENS.'/'.$current['id'], $old);
        self::assertResponseStatusCodeSame(204);
        $this->assertStatus($current['token'], 401);
        $this->assertStatus($other, 200);
    }

    public function testAnotherUserCannotReachTheSession(): void
    {
        $old = $this->issue();
        $current = $this->rotate($old);
        $stranger = self::personaApiToken(Persona::EDITOR)['secret'];

        foreach ([$this->row($old)['id'], $current['id']] as $id) {
            $this->request('DELETE', self::TOKENS.'/'.$id, $stranger);
            self::assertResponseStatusCodeSame(404);
        }
        $this->assertStatus($current['token'], 200);
    }

    /**
     * Nothing readable in the database, nor in the logs; the rotation sends no email.
     */
    public function testSecretsStaySecret(): void
    {
        $this->client->disableReboot();
        $old = $this->issue();
        $transport = self::getContainer()->has('messenger.transport.async') ? self::getContainer()->get('messenger.transport.async') : null;
        $current = $this->rotate($old)['token'];
        $row = $this->row($old);

        foreach ([$old, $current] as $secret) {
            self::assertStringNotContainsString(substr($secret, 4), (string) json_encode($this->family($old)));
        }
        self::assertStringNotContainsString(substr($current, 4), (string) base64_decode((string) $row['sealed_successor'], true));
        self::assertSame(ApiTokenIssuer::hashSecret($current), $this->row($current)['secret_hash']);
        if ($transport instanceof InMemoryTransport) {
            $ids = array_map(static fn ($envelope) => $envelope->getMessage() instanceof ApiTokenIssuedMessage ? $envelope->getMessage()->getTokenId() : null, $transport->getSent());
            self::assertNotContains((int) $this->row($current)['id'], $ids);
        }

        // The next rotation, once the grace period is over, erases the way from the old secret to the new ones.
        $this->update($old, ['rotated_at' => '-31 seconds']);
        self::em()->clear();
        $this->rotate($current);
        self::assertResponseStatusCodeSame(201);
        self::assertNull($this->row($old)['sealed_successor']);
        self::assertNotNull($this->row($current)['sealed_successor']);
    }

    private function issue(bool $readOnly = false, bool $administration = true, ?User $user = null, ?\DateTimeImmutable $sessionExpiresAt = null): string
    {
        return self::getContainer()->get(ApiTokenIssuer::class)->issue(
            $user ?? self::em()->getReference(User::class, $this->user->getId()) ?? $this->user,
            'Back-office',
            ApiTokenOrigin::WEB,
            $readOnly,
            lifetimeMinutes: 15,
            administration: $administration,
            sessionExpiresAt: $sessionExpiresAt ?? new \DateTimeImmutable('+24 hours'),
        )['secret'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function rotate(?string $secret, array $body = [], ?string $ip = null): array
    {
        $this->client->jsonRequest('POST', self::ROTATE, $body, [
            'REMOTE_ADDR' => $ip ?? self::ip(),
            'HTTP_ORIGIN' => self::ORIGIN,
            ...null !== $secret ? ['HTTP_AUTHORIZATION' => 'Bearer '.$secret] : [],
        ]);

        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertNotLogged([$secret, $data['token'] ?? null]);

        return $data;
    }

    private function assertCannotRotate(?string $secret): void
    {
        $data = $this->rotate($secret);
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('error="invalid_token"', (string) $this->client->getResponse()->headers->get('www-authenticate'));
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertArrayNotHasKey('token', $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function request(string $method, string $uri, string $secret): array
    {
        $this->client->request($method, $uri, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'HTTP_ACCEPT' => 'application/ld+json']);

        $this->assertNotLogged([$secret]);

        return json_decode((string) $this->client->getResponse()->getContent() ?: '[]', true, flags: \JSON_THROW_ON_ERROR);
    }

    private function assertStatus(string $secret, int $status): void
    {
        $this->request('GET', self::TOKENS, $secret);
        self::assertResponseStatusCodeSame($status);
    }

    private static function ip(): string
    {
        return '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $secret): array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM api_tokens WHERE secret_hash = ?', [ApiTokenIssuer::hashSecret($secret)]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function family(string $secret): array
    {
        return self::connection()->fetchAllAssociative('SELECT * FROM api_tokens WHERE family = ? ORDER BY id', [$this->row($secret)['family']]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function currents(string $secret): array
    {
        return array_values(array_filter($this->family($secret), static fn (array $row) => null === $row['rotated_at'] && null === $row['revoked_at']));
    }

    /**
     * @param array<string, string> $dates
     */
    private function update(string $secret, array $dates): void
    {
        self::connection()->update('api_tokens', array_map(static fn (string $date) => (new \DateTimeImmutable($date))->format('Y-m-d H:i:s'), $dates), ['secret_hash' => ApiTokenIssuer::hashSecret($secret)]);
        self::em()->clear();
    }

    private function revokeAllOf(Persona $persona): void
    {
        self::connection()->executeStatement("DELETE FROM api_tokens WHERE created_from = 'web' AND user_id = ?", [self::persona($persona)->getId()]);
    }

    /**
     * @return list<string>
     */
    private function replayLogs(): array
    {
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $messages = [];
        foreach ($handler->getRecords() as $record) {
            if (str_contains($record->message, 'a token already replaced was used again')) {
                $entity = $record->context['entity'] ?? null;
                self::assertInstanceOf(User::class, $entity);
                self::assertSame($this->user->getId(), $entity->getId());
                $messages[] = $record->message;
            }
        }

        return $messages;
    }

    /**
     * No secret in the records of the last request, debug level included.
     *
     * @param list<string|null> $secrets
     */
    private function assertNotLogged(array $secrets): void
    {
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        foreach ($handler->getRecords() as $record) {
            $text = $record->message.json_encode($record->context, \JSON_PARTIAL_OUTPUT_ON_ERROR);
            foreach (array_filter($secrets) as $secret) {
                self::assertStringNotContainsString(substr($secret, 4), $text);
            }
        }
    }
}
