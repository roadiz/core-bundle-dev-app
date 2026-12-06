<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Effect;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class CheckResultTest extends TestCase
{
    public function testWithoutViolationIsValid(): void
    {
        $result = new CheckResult(changes: ['status' => ['from' => 'DRAFT', 'to' => 'PUBLISHED']], warnings: ['expired']);

        self::assertTrue($result->isValid());
        $result->throwIfInvalid(new \stdClass());
    }

    public function testViolationsThrowValidationFailedException(): void
    {
        $input = new \stdClass();
        $violations = new ConstraintViolationList([new ConstraintViolation('Blank.', null, [], $input, 'title', '')]);
        $result = new CheckResult($violations);

        self::assertFalse($result->isValid());
        try {
            $result->throwIfInvalid($input);
            self::fail('Violations must throw.');
        } catch (ValidationFailedException $exception) {
            self::assertSame($violations, $exception->getViolations());
            self::assertSame($input, $exception->getValue());
        }
    }
}
