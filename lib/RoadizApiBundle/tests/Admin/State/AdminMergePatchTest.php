<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\State;

use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormRetentionTime;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * AdminMergePatch with the application serializer, on a Core input with nullable and non-nullable scalars, an enum
 * and a date.
 */
final class AdminMergePatchTest extends KernelTestCase
{
    private const array FIELDS = ['description', 'retentionTime', 'open', 'closeDate'];

    public function testAppliesAllowedFields(): void
    {
        $input = $this->input();
        $patched = $this->mergePatch()->apply($input, [
            'description' => 'Updated',
            'retentionTime' => 'P1M',
            'open' => false,
            'closeDate' => '2027-01-31T10:00:00+01:00',
            // Not allowed, unknown: ignored.
            'displayName' => 'Renamed',
            'unknown' => 'x',
        ], self::FIELDS);

        self::assertSame($input, $patched);
        self::assertSame('Updated', $input->description);
        self::assertSame(CustomFormRetentionTime::OneMonth, $input->retentionTime);
        self::assertFalse($input->open);
        self::assertSame('2027-01-31T10:00:00+01:00', $input->closeDate?->format(\DATE_ATOM));
        self::assertSame('Contact', $input->displayName);
        // Absent: unchanged.
        self::assertSame('contact@example.test', $input->email);
    }

    /**
     * Doctrine stores a date without its offset: another one than that of the server would store another instant.
     */
    public function testDatesAreInTheTimeZoneOfTheServer(): void
    {
        $input = $this->mergePatch()->apply($this->input(), ['closeDate' => '2027-01-31T10:00:00+09:00'], self::FIELDS);

        self::assertSame(date_default_timezone_get(), $input->closeDate?->getTimezone()->getName());
        self::assertEquals(new \DateTime('2027-01-31T01:00:00Z'), $input->closeDate);

        // Without offset: a date of the server.
        $input = $this->mergePatch()->apply($input, ['closeDate' => '2027-01-31'], self::FIELDS);
        self::assertSame('2027-01-31 00:00:00', $input->closeDate?->format('Y-m-d H:i:s'));
    }

    public function testNullClearsNullableFields(): void
    {
        $input = $this->mergePatch()->apply($this->input(), ['description' => null, 'retentionTime' => null, 'closeDate' => null], self::FIELDS);

        self::assertNull($input->description);
        self::assertNull($input->retentionTime);
        self::assertNull($input->closeDate);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidPatches(): iterable
    {
        yield 'null on a non-nullable field' => [['open' => null], 'open', 'This value should not be null.'];
        yield 'scalar type' => [['open' => 'yes'], 'open', 'This value should be of type bool.'];
        yield 'enum value' => [['retentionTime' => 'P5D'], 'retentionTime', 'This value should be one of: "P7D", "P14D", "P1M", "P3M", "P6M", "P1Y", "P2Y".'];
        yield 'date' => [['closeDate' => 'not a date'], 'closeDate', 'This value is not a valid datetime.'];
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @dataProvider invalidPatches
     */
    public function testInvalidValuesAre422(array $patch, string $path, string $message): void
    {
        try {
            $this->mergePatch()->apply($this->input(), $patch, self::FIELDS);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $exception) {
            $violations = $exception->getConstraintViolationList();
            self::assertCount(1, $violations);
            self::assertSame($path, $violations[0]->getPropertyPath());
            self::assertSame($message, $violations[0]->getMessage());
        }
    }

    public function testBody(): void
    {
        self::assertSame(['a' => null], AdminMergePatch::body(new Request(content: '{"a":null}')));
        self::assertSame([], AdminMergePatch::body(null));
        foreach (['[1]', 'nope'] as $content) {
            try {
                AdminMergePatch::body(new Request(content: $content));
                self::fail('Expected a 400 for '.$content);
            } catch (BadRequestHttpException) {
            }
        }
    }

    private function mergePatch(): AdminMergePatch
    {
        $denormalizer = static::getContainer()->get('serializer');
        \assert($denormalizer instanceof DenormalizerInterface);

        return new AdminMergePatch($denormalizer);
    }

    private function input(): CustomFormInput
    {
        return new CustomFormInput('Contact', 'Initial', 'contact@example.test', CustomFormRetentionTime::OneWeek, true, new \DateTime('2026-12-31'));
    }
}
