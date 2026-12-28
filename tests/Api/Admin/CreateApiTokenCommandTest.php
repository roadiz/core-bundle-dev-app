<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Message\ApiTokenIssuedMessage;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `bin/console api:token:create`: secret shown once and stored as a hash, common issuing
 * condition (ROLE_BACKEND_USER, UserChecker), bounded lifetime, owner notified.
 */
final class CreateApiTokenCommandTest extends KernelTestCase
{
    use PersonaClientTrait;

    private function tester(): CommandTester
    {
        return new CommandTester((new Application(self::bootKernel()))->find('api:token:create'));
    }

    public function testIssuesReadOnlyTokenAndShowsSecretOnce(): void
    {
        $tester = $this->tester();
        $tester->execute([
            'username' => Persona::EDITOR->username(),
            '--name' => 'ci deploy',
            '--expires' => '7',
            '--read-only' => true,
        ]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(1, preg_match('/^(rzp_[0-9a-f]{64})$/m', $tester->getDisplay(), $matches));
        $token = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)
            ->findOneBy(['secretHash' => hash('sha256', $matches[1])]);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertSame('ci deploy', $token->getName());
        self::assertTrue($token->isReadOnly());
        self::assertTrue($token->hasAdministration());
        self::assertSame(ApiTokenOrigin::CONSOLE, $token->getCreatedFrom());
        self::assertSame(Persona::EDITOR->username(), $token->getUser()->getUsername());
        self::assertEqualsWithDelta((new \DateTimeImmutable('+7 days'))->getTimestamp(), $token->getExpiresAt()->getTimestamp(), 60);
        self::assertNotSame($matches[1], $token->getSecretHash());

        // The owner is notified, as for every issued token (the message never carries the secret).
        $sent = array_map(fn ($envelope) => $envelope->getMessage(), iterator_to_array(self::getContainer()->get('messenger.transport.async')->getSent()));
        self::assertEquals([new ApiTokenIssuedMessage((int) $token->getId())], array_values(array_filter($sent, fn (object $message) => $message instanceof ApiTokenIssuedMessage)));
    }

    public function testIssuesTokenWithoutAdministration(): void
    {
        $tester = $this->tester();
        $tester->execute(['username' => Persona::SUPERADMIN->username(), '--name' => 'agent', '--no-admin' => true]);

        $tester->assertCommandIsSuccessful();
        // SymfonyStyle wraps the message: compare with collapsed whitespace.
        self::assertStringContainsString('without administration', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame(1, preg_match('/^(rzp_[0-9a-f]{64})$/m', $tester->getDisplay(), $matches));
        $token = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)
            ->findOneBy(['secretHash' => hash('sha256', $matches[1])]);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertFalse($token->hasAdministration());
        self::assertFalse($token->isReadOnly());
    }

    public function testDefaultLifetime(): void
    {
        ['token' => $token] = self::personaApiToken(Persona::BACKEND_MINIMAL);

        self::assertFalse($token->isReadOnly());
        self::assertEqualsWithDelta((new \DateTimeImmutable('+30 days'))->getTimestamp(), $token->getExpiresAt()->getTimestamp(), 60);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedProvider(): iterable
    {
        $editor = Persona::EDITOR->username();

        yield 'unknown user' => [['username' => 'nobody_'.bin2hex(random_bytes(4)), '--name' => 'x'], 'does not exist'];
        yield 'missing name' => [['username' => $editor], '--name is required'];
        yield 'blank name' => [['username' => $editor, '--name' => '  '], '--name is required'];
        yield 'lifetime above maximum' => [['username' => $editor, '--name' => 'x', '--expires' => '91'], 'between 1 and 90 days'];
        yield 'zero lifetime' => [['username' => $editor, '--name' => 'x', '--expires' => '0'], 'between 1 and 90 days'];
        yield 'non numeric lifetime' => [['username' => $editor, '--name' => 'x', '--expires' => '1y'], 'number of days'];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @dataProvider refusedProvider
     */
    public function testRefused(array $input, string $message): void
    {
        $tester = $this->tester();
        $count = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)->count([]);

        self::assertNotSame(Command::SUCCESS, $tester->execute($input));
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertDoesNotMatchRegularExpression('/rzp_[0-9a-f]{64}/', $tester->getDisplay());
        self::assertSame($count, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)->count([]));
    }

    public function testRefusesUsersOutsideTheBackOfficeOrRefusedByUserChecker(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        $user = self::persona(Persona::BACKEND_MINIMAL);

        $user->setUserRoles(['ROLE_USER']);
        try {
            $issuer->issue($user, 'x', ApiTokenOrigin::CONSOLE);
            self::fail('A user without ROLE_BACKEND_USER must not get a token.');
        } catch (\Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException $exception) {
            self::assertStringContainsString('back-office users', $exception->getMessage());
        }

        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setEnabled(false);
        try {
            $issuer->issue($user, 'x', ApiTokenOrigin::CONSOLE);
            self::fail('A disabled user must not get a token.');
        } catch (\Symfony\Component\Security\Core\Exception\AuthenticationException) {
            self::addToAssertionCount(1);
        } finally {
            $em->clear();
        }
    }
}
