<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use OTPHP\TOTP;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\TwoFactorBundle\Entity\TwoFactorUser;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET|DELETE /api/admin/users/{id}/tokens[/{tokenId}]`: personal tokens of any user, superadmins only (404 unless the
 * user is viewable, then 403), secrets never exposed. `DELETE /api/admin/users/{id}/two_factor` (RoadizTwoFactorBundle):
 * TwoFactorResetter, which revokes the personal tokens of the user.
 */
final class UserTokensTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $prefix;
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->prefix = 'api-utok-'.substr(md5(uniqid('', true)), 0, 10);
        $this->maxLogId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(User::class)->findAll() as $user) {
            if (str_starts_with($user->getUsername(), $this->prefix)) {
                $em->remove($user);
            }
        }
        $em->flush();
        $em->getConnection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testSuperAdminListsAndReadsTokensWithoutSecrets(): void
    {
        $user = $this->createUser();
        ['id' => $tokenId, 'secret' => $secret] = $this->issue($user, readOnly: true);
        $revoked = $this->issue($user);
        $this->revoke($revoked['id']);
        $base = '/api/admin/users/'.$user->getId().'/tokens';

        $response = $this->send('GET', $base.'?itemsPerPage=100', Persona::SUPERADMIN);
        self::assertResponseIsSuccessful();
        $members = $response->toArray()['hydra:member'];
        self::assertSame([$tokenId], array_column($members, 'id'), 'active tokens only');
        self::assertSame($base.'/'.$tokenId, $members[0]['@id']);
        self::assertSame(['user' => $user->getId(), 'name' => 'test', 'readOnly' => true, 'administration' => true, 'createdFrom' => 'console'], [
            'user' => $members[0]['user'], 'name' => $members[0]['name'], 'readOnly' => $members[0]['readOnly'],
            'administration' => $members[0]['administration'], 'createdFrom' => $members[0]['createdFrom'],
        ]);
        foreach (['secret', 'secretHash', 'hash', 'current'] as $hidden) {
            self::assertArrayNotHasKey($hidden, $members[0]);
        }
        self::assertStringNotContainsString($secret, $response->getContent());
        self::assertStringNotContainsString(ApiTokenIssuer::hashSecret($secret), $response->getContent());

        $item = $this->send('GET', $base.'/'.$tokenId, Persona::SUPERADMIN);
        self::assertResponseIsSuccessful();
        self::assertSame($tokenId, $item->toArray()['id']);
        self::assertStringNotContainsString(ApiTokenIssuer::hashSecret($secret), $item->getContent());

        $this->send('GET', $base.'/'.$revoked['id'], Persona::SUPERADMIN);
        self::assertProblemJson(404);
        // A token of another user is never read through this user.
        $other = $this->issue($this->createUser());
        $this->send('GET', $base.'/'.$other['id'], Persona::SUPERADMIN);
        self::assertProblemJson(404);
        $this->send('GET', '/api/admin/users/999999999/tokens', Persona::SUPERADMIN);
        self::assertProblemJson(404);
    }

    /**
     * A user manager views the user but never their tokens (403); an item of a user it may not view is a 404. The
     * collection is refused before reading (403): no user id oracle.
     */
    public function testOnlySuperAdminsAdministerTokens(): void
    {
        $user = $this->createUser();
        $tokenId = $this->issue($user)['id'];
        $superAdmin = self::persona(Persona::SUPERADMIN);
        $superAdminTokenId = (int) self::personaApiToken(Persona::SUPERADMIN)['token']->getId();

        foreach ([
            [Persona::USER_MANAGER, $user->getId(), $tokenId, 403],
            [Persona::USER_MANAGER, $superAdmin->getId(), $superAdminTokenId, 404],
            [Persona::EDITOR, $user->getId(), $tokenId, 404],
        ] as [$persona, $userId, $id, $status]) {
            $base = '/api/admin/users/'.$userId.'/tokens';
            $this->send('GET', $base, $persona);
            self::assertProblemJson(403);
            foreach ([['GET', $base.'/'.$id], ['DELETE', $base.'/'.$id], ['DELETE', $base.'/'.$id.'?dryRun=1']] as [$method, $uri]) {
                $this->send($method, $uri, $persona);
                self::assertResponseStatusCodeSame($status, $persona->value.' '.$method.' '.$uri);
            }
            self::assertNull($this->revokedAt($id));
        }
    }

    public function testRevocationIsEffectiveAndLogged(): void
    {
        $user = $this->createUser();
        ['id' => $tokenId, 'secret' => $secret] = $this->issue($user);
        $kept = $this->issue($user);
        $uri = '/api/admin/users/'.$user->getId().'/tokens/'.$tokenId;
        $this->assertAuthenticates($secret, 200);

        $etag = $this->send('GET', $uri, Persona::SUPERADMIN)->getHeaders()['etag'][0] ?? '';
        self::assertMatchesRegularExpression('#^"[A-Za-z0-9_-]{22}"$#', $etag);
        // Each authentication touches `lastUsedAt`, left out of the ETag.
        $this->assertAuthenticates($secret, 200);
        self::assertSame($etag, $this->send('GET', $uri, Persona::SUPERADMIN)->getHeaders()['etag'][0] ?? '');

        $this->send('DELETE', $uri, Persona::SUPERADMIN, ['If-Match' => '"stale"']);
        self::assertProblemJson(412);
        $this->send('DELETE', $uri, Persona::SUPERADMIN, ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->logged('Personal API token “test” of user “'.$user->getUsername().'” was revoked.', $user));

        self::assertNotNull($this->revokedAt($tokenId));
        $this->assertAuthenticates($secret, 401);
        $this->assertAuthenticates($kept['secret'], 200);
        $this->send('DELETE', $uri, Persona::SUPERADMIN);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenOnlyChecks(): void
    {
        $user = $this->createUser();
        $tokenId = $this->issue($user)['id'];
        $uri = '/api/admin/users/'.$user->getId().'/tokens/'.$tokenId;

        $this->send('DELETE', $uri, Persona::SUPERADMIN, readOnly: true);
        self::assertProblemJson(403);
        $response = $this->send('DELETE', $uri.'?dryRun=1', Persona::SUPERADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([\sprintf('users/%d/tokens/%d', $user->getId(), $tokenId) => ['from' => 'test', 'to' => null]], $response->toArray()['changes']);
        self::assertNull($this->revokedAt($tokenId));
    }

    /**
     * Without administration, ROLE_SUPERADMIN is never granted: 403 on the own account; the items of other users are
     * a 404 (not viewable without ROLE_ACCESS_USERS).
     */
    public function testTokenWithoutAdministrationIsRefused(): void
    {
        ['token' => $token, 'secret' => $secret] = self::personaApiToken(Persona::SUPERADMIN, administration: false);
        $base = '/api/admin/users/'.$token->getUser()->getId().'/tokens';
        foreach ([['GET', $base], ['GET', $base.'/'.$token->getId()], ['DELETE', $base.'/'.$token->getId()], ['DELETE', $base.'/'.$token->getId().'?dryRun=1']] as [$method, $uri]) {
            $this->send($method, $uri, $secret);
            self::assertResponseStatusCodeSame(403, $method.' '.$uri);
        }
        self::assertNull($this->revokedAt((int) $token->getId()));
        $other = $this->createUser();
        $this->send('GET', '/api/admin/users/'.$other->getId().'/tokens/'.$this->issue($other)['id'], $secret);
        self::assertProblemJson(404);
    }

    public function testTwoFactorResetRevokesTokensAndIsLogged(): void
    {
        $user = $this->createUser(twoFactor: true);
        ['id' => $tokenId, 'secret' => $secret] = $this->issue($user);
        $uri = '/api/admin/users/'.$user->getId().'/two_factor';

        // Checks only: read-only token, then dry run.
        $this->send('DELETE', $uri, Persona::USER_MANAGER, readOnly: true);
        self::assertProblemJson(403);
        $response = $this->send('DELETE', $uri.'?dryRun=1', Persona::USER_MANAGER, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([\sprintf('users/%d/twoFactorAuthentication', $user->getId()) => ['from' => true, 'to' => false]], $response->toArray()['changes']);
        self::assertTrue($this->hasTwoFactor($user));
        $this->assertAuthenticates($secret, 200);

        // The If-Match of the user item.
        $this->send('DELETE', $uri, Persona::USER_MANAGER, ['If-Match' => '"stale"']);
        self::assertProblemJson(412);
        // As in Rozier: a user manager resets a user (UserVoter::EDIT_SECURITY).
        $this->send('DELETE', $uri, Persona::USER_MANAGER);
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->logged('Two-factor authentication of user “'.$user->getUsername().'” was reset.', $user));
        self::assertFalse($this->hasTwoFactor($user));
        self::assertNotNull($this->revokedAt($tokenId));
        $this->assertAuthenticates($secret, 401);

        // Nothing left to reset.
        $this->send('DELETE', $uri, Persona::USER_MANAGER);
        self::assertProblemJson(422);
    }

    public function testTwoFactorResetIsVoted(): void
    {
        $user = $this->createUser(twoFactor: true);
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN'], twoFactor: true);

        $this->send('DELETE', '/api/admin/users/'.$user->getId().'/two_factor', Persona::EDITOR);
        self::assertProblemJson(404);
        $this->send('DELETE', '/api/admin/users/'.$superAdmin->getId().'/two_factor', Persona::USER_MANAGER);
        self::assertProblemJson(404);
        // Viewable own account, but EDIT_SECURITY is refused on it.
        $this->send('DELETE', '/api/admin/users/'.self::persona(Persona::USER_MANAGER)->getId().'/two_factor', Persona::USER_MANAGER);
        self::assertProblemJson(403);
        $this->send('DELETE', '/api/admin/users/'.$user->getId().'/two_factor', self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret']);
        self::assertProblemJson(404);
        self::assertTrue($this->hasTwoFactor($user));

        $this->send('DELETE', '/api/admin/users/'.$superAdmin->getId().'/two_factor', Persona::SUPERADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->hasTwoFactor($superAdmin));
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona|string $persona, array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $this->em()->clear();

        return self::createClient()->request($method, $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/ld+json', ...$headers],
        ]);
    }

    private function assertAuthenticates(string $secret, int $status): void
    {
        self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame($status);
    }

    /**
     * Whether the kernel of the last request logged this message on the user.
     */
    private function logged(string $message, User $user): bool
    {
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);

        return [] !== array_filter($handler->getRecords(), fn ($record) => $record->message === $message
            && ($record->context['entity'] ?? null) instanceof User
            && $record->context['entity']->getId() === $user->getId());
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles = ['ROLE_BACKEND_USER'], bool $twoFactor = false): User
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->prefix.'-'.bin2hex(random_bytes(3)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles($roles);
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        $user->setEnabled(true);
        $em->persist($user);
        if ($twoFactor) {
            $twoFactorUser = new TwoFactorUser();
            $twoFactorUser->setUser($user);
            $twoFactorUser->setSecret(TOTP::create()->getSecret());
            $twoFactorUser->setActivatedAt(new \DateTime());
            $em->persist($twoFactorUser);
        }
        $em->flush();

        return $user;
    }

    /**
     * @return array{id: int, secret: string}
     */
    private function issue(User $user, bool $readOnly = false): array
    {
        ['token' => $token, 'secret' => $secret] = self::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'test', ApiTokenOrigin::CONSOLE, $readOnly);

        return ['id' => (int) $token->getId(), 'secret' => $secret];
    }

    private function revoke(int $tokenId): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ?', [$tokenId]);
    }

    private function revokedAt(int $tokenId): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$tokenId]) ?: null;
    }

    private function hasTwoFactor(User $user): bool
    {
        return false !== $this->em()->getConnection()->fetchOne('SELECT 1 FROM two_factor_users WHERE user_id = ?', [$user->getId()]);
    }
}
