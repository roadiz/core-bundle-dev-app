<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Entity\User;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET|DELETE /api/admin/me/tokens/{id}`: own tokens only (404 otherwise), REVOKE_OWN, and a
 * read-only token may only revoke itself. A revocation is logged on the user, `dryRun=1` revokes nothing.
 */
final class MeTokensTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->maxLogId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);
        parent::tearDown();
    }

    /**
     * Owner of the request token × target token ⇒ expected status.
     *
     * @return iterable<string, array{bool, string, string, int}> read-only request token, method, target, status
     */
    public static function matrixProvider(): iterable
    {
        foreach ([false => 'write', true => 'read_only'] as $readOnly => $label) {
            $readOnly = (bool) $readOnly;
            yield $label.' GET current' => [$readOnly, 'GET', 'current', 200];
            yield $label.' GET other own' => [$readOnly, 'GET', 'own', 200];
            yield $label.' GET other user' => [$readOnly, 'GET', 'other_user', 404];
            yield $label.' GET revoked own' => [$readOnly, 'GET', 'revoked_own', 404];
            yield $label.' GET unknown' => [$readOnly, 'GET', 'unknown', 404];
            yield $label.' DELETE other user' => [$readOnly, 'DELETE', 'other_user', 404];
            yield $label.' DELETE unknown' => [$readOnly, 'DELETE', 'unknown', 404];
            yield $label.' DELETE current' => [$readOnly, 'DELETE', 'current', 204];
            yield $label.' DELETE other own' => [$readOnly, 'DELETE', 'own', $readOnly ? 403 : 204];
        }
    }

    /**
     * @dataProvider matrixProvider
     */
    public function testMatrix(bool $readOnly, string $method, string $target, int $status): void
    {
        ['token' => $current, 'secret' => $secret] = self::personaApiToken(Persona::EDITOR, $readOnly);
        $own = self::personaApiToken(Persona::EDITOR)['token'];
        $revokedOwn = self::personaApiToken(Persona::EDITOR)['token'];
        $revokedOwn->revoke();
        $otherUser = self::personaApiToken(Persona::PUBLISHER)['token'];
        self::getContainer()->get('doctrine')->getManager()->flush();

        $id = match ($target) {
            'current' => $current->getId(),
            'own' => $own->getId(),
            'revoked_own' => $revokedOwn->getId(),
            'other_user' => $otherUser->getId(),
            default => 999999999,
        };

        $client = self::createClient();
        $client->request($method, '/api/admin/me/tokens/'.$id, ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame($status);

        if ('GET' === $method && 200 === $status) {
            $body = $client->getResponse()?->toArray() ?? [];
            self::assertSame($id, $body['id'] ?? null);
            self::assertSame('current' === $target, $body['current'] ?? null);
        }
        if (204 === $status) {
            // The revoked token no longer authenticates; the request token still does unless revoked.
            $connection = self::getContainer()->get('doctrine')->getConnection();
            self::assertNotNull($connection->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$id]));
            $client->request('GET', '/api/admin/me/tokens', ['auth_bearer' => $secret]);
            self::assertResponseStatusCodeSame('current' === $target ? 401 : 200);
        }
        if (\in_array($status, [403, 404], true) && 'DELETE' === $method && 'unknown' !== $target) {
            $connection = self::getContainer()->get('doctrine')->getConnection();
            self::assertNull($connection->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$id]));
        }
    }

    public function testRevocationIgnoresIfMatch(): void
    {
        // `lastUsedAt` and `current` change without any write: a GET then DELETE must never fail on If-Match.
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $own = self::personaApiToken(Persona::EDITOR)['token'];
        $client = self::createClient();
        $etag = $client->request('GET', '/api/admin/me/tokens/'.$own->getId(), ['auth_bearer' => $secret])->getHeaders()['etag'][0] ?? '';
        // No admin ETag (API Platform may still send its body hash).
        self::assertDoesNotMatchRegularExpression('#^"[A-Za-z0-9_-]{22}"$#', $etag);

        $client->request('DELETE', '/api/admin/me/tokens/'.$own->getId(), ['auth_bearer' => $secret, 'headers' => ['If-Match' => '"stale"']]);
        self::assertResponseStatusCodeSame(204);
    }

    public function testRevocationDryRunAndLog(): void
    {
        // A read-only token may dry run and revoke itself.
        ['token' => $current, 'secret' => $secret] = self::personaApiToken(Persona::EDITOR, true);
        $user = self::persona(Persona::EDITOR);
        $uri = '/api/admin/me/tokens/'.$current->getId();
        $message = 'Personal API token “'.$current->getName().'” was revoked.';
        $client = self::createClient();
        $client->disableReboot();

        $response = $client->request('DELETE', $uri.'?dryRun=1', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'changes' => [\sprintf('users/%d/tokens/%d', $user->getId(), $current->getId()) => ['from' => $current->getName(), 'to' => null]],
            'warnings' => [],
        ], $response->toArray());
        self::assertNull($this->connection()->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$current->getId()]));
        self::assertFalse($this->logged($message, $user));

        $client->request('DELETE', $uri, ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(204);
        self::assertNotNull($this->connection()->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$current->getId()]));
        self::assertTrue($this->logged($message, $user));
    }

    /**
     * Whether the kernel logged this message on the user.
     */
    private function logged(string $message, User $user): bool
    {
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);

        return [] !== array_filter($handler->getRecords(), fn ($record) => $record->message === $message
            && ($record->context['entity'] ?? null) instanceof User
            && $record->context['entity']->getId() === $user->getId());
    }

    private function connection(): Connection
    {
        return self::getContainer()->get('doctrine')->getConnection();
    }
}
