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

    public function testMergeKeepsOrderAndLastChange(): void
    {
        $first = new ConstraintViolation('First.', null, [], null, 'a', null);
        $second = new ConstraintViolation('Second.', null, [], null, 'b', null);
        $violations = new ConstraintViolationList([$first]);

        $result = CheckResult::merge(
            new CheckResult($violations, ['b' => ['from' => 1, 'to' => 2], 'a' => ['from' => 1, 'to' => 2]], ['one']),
            new CheckResult(),
            new CheckResult(new ConstraintViolationList([$second]), ['b' => ['from' => 1, 'to' => 3], 'c' => ['from' => null, 'to' => 1]], ['two', 'one']),
        );

        self::assertSame([$first, $second], iterator_to_array($result->violations));
        self::assertCount(1, $violations, 'Merged results are left unchanged.');
        self::assertSame([
            'b' => ['from' => 1, 'to' => 3],
            'a' => ['from' => 1, 'to' => 2],
            'c' => ['from' => null, 'to' => 1],
        ], $result->changes);
        self::assertSame(['one', 'two', 'one'], $result->warnings);
        self::assertEquals(new CheckResult(), CheckResult::merge());
    }

    public function testDiffComparesStrictlyInTheOrderOfTheNewValues(): void
    {
        self::assertSame([
            'items/1/weight' => ['from' => 1, 'to' => '1'],
            'items/1/name' => ['from' => 'Old', 'to' => null],
            'items/1/added' => ['from' => null, 'to' => false],
        ], CheckResult::diff(
            'items/1/',
            ['name' => 'Old', 'same' => [1, 2], 'removed' => 'x', 'weight' => 1],
            ['weight' => '1', 'same' => [1, 2], 'name' => null, 'added' => false, 'addedNull' => null],
        ));
    }
}
