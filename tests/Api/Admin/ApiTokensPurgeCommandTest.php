<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Entity\ApiAuthorizationCode;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * api:tokens:purge deletes tokens expired or revoked for longer than `roadiz_api.admin.token_retention_days` days, and
 * expired authorization codes.
 */
final class ApiTokensPurgeCommandTest extends KernelTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;

    private const string PREFIX = 'purge test ';

    #[\Override]
    protected function tearDown(): void
    {
        self::connection()->executeStatement('DELETE FROM api_tokens WHERE name LIKE ?', [self::PREFIX.'%']);
        self::connection()->executeStatement('DELETE FROM api_authorization_codes WHERE client_name LIKE ?', [self::PREFIX.'%']);

        parent::tearDown();
    }

    public function testOnlyOldInactiveTokensAreDeleted(): void
    {
        $user = self::persona(Persona::EDITOR);
        foreach ([
            // name => [expires_at, revoked_at]
            'active' => ['+1 day', null],
            'expired recently' => ['-89 days', null],
            'expired long ago' => ['-91 days', null],
            'revoked recently' => ['+1 day', '-89 days'],
            'revoked long ago' => ['+1 day', '-91 days'],
        ] as $name => [$expiresAt, $revokedAt]) {
            $token = new ApiToken($user, self::PREFIX.$name, hash('sha256', random_bytes(8)), false, new \DateTimeImmutable($expiresAt), ApiTokenOrigin::CONSOLE);
            self::em()->persist($token);
            self::em()->flush();
            if (null !== $revokedAt) {
                self::connection()->update('api_tokens', ['revoked_at' => (new \DateTimeImmutable($revokedAt))->format('Y-m-d H:i:s')], ['id' => $token->getId()]);
            }
        }
        // Rotated tokens stay as long as their session may last, however old, to detect their replay.
        foreach (['rotated, session running' => '+1 hour', 'rotated, session over' => '-1 minute'] as $name => $sessionExpiresAt) {
            $token = new ApiToken($user, self::PREFIX.$name, hash('sha256', random_bytes(8)), false, new \DateTimeImmutable('-91 days'), ApiTokenOrigin::WEB, true, bin2hex(random_bytes(16)), new \DateTimeImmutable($sessionExpiresAt));
            self::em()->persist($token);
            self::em()->flush();
            self::connection()->update('api_tokens', ['rotated_at' => (new \DateTimeImmutable('-91 days'))->format('Y-m-d H:i:s')], ['id' => $token->getId()]);
        }
        foreach (['pending' => '+1 minute', 'expired' => '-1 minute'] as $name => $expiresAt) {
            self::em()->persist(new ApiAuthorizationCode($user, hash('sha256', random_bytes(8)), self::PREFIX.$name, 'http://127.0.0.1:50000/callback', 'challenge', false, null, new \DateTimeImmutable($expiresAt)));
        }
        self::em()->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('api:tokens:purge'));
        self::assertSame(0, $tester->execute([]));

        $names = fn (string $table, string $column): array => self::connection()->fetchFirstColumn(\sprintf('SELECT %1$s FROM %2$s WHERE %1$s LIKE ? ORDER BY id', $column, $table), [self::PREFIX.'%']);
        self::assertSame([self::PREFIX.'active', self::PREFIX.'expired recently', self::PREFIX.'revoked recently', self::PREFIX.'rotated, session running'], $names('api_tokens', 'name'));
        self::assertSame([self::PREFIX.'pending'], $names('api_authorization_codes', 'client_name'));
    }
}
