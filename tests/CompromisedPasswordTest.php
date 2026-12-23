<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\UserBundle\Api\Dto\UserInput;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;
use Symfony\Component\Validator\Constraints\NotCompromisedPasswordValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;

/**
 * The compromised password check is skipped when its service is unreachable: it must not block accounts.
 */
final class CompromisedPasswordTest extends TestCase
{
    private const string PASSWORD = 'Correct-horse-battery-staple-42';

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function classProvider(): iterable
    {
        yield 'user' => [User::class];
        yield 'user registration' => [UserInput::class];
    }

    /**
     * @dataProvider classProvider
     *
     * @param class-string $class
     */
    public function testUnreachableServiceIsSkippedAndCompromisedPasswordRefused(string $class): void
    {
        self::assertSame([], $this->violations($class, new MockResponse('', ['error' => 'unreachable'])));
        self::assertSame([], $this->violations($class, new MockResponse('', ['http_code' => 503])));
        self::assertSame(
            [NotCompromisedPassword::COMPROMISED_PASSWORD_ERROR],
            $this->violations($class, new MockResponse(substr(strtoupper(sha1(self::PASSWORD)), 5).':3')),
        );
    }

    /**
     * @param class-string $class
     *
     * @return list<string|null>
     */
    private function violations(string $class, MockResponse $response): array
    {
        $validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                NotCompromisedPasswordValidator::class => new NotCompromisedPasswordValidator(new MockHttpClient($response)),
            ]))
            ->getValidator();
        $codes = [];
        foreach ($validator->validatePropertyValue($class, 'plainPassword', self::PASSWORD) as $violation) {
            $codes[] = $violation->getCode();
        }

        return $codes;
    }
}
