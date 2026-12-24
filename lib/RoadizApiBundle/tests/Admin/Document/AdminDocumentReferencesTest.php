<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Document;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentReferences;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class AdminDocumentReferencesTest extends KernelTestCase
{
    public function testErrorsNameTheProperty(): void
    {
        $references = static::getContainer()->get(AdminDocumentReferences::class);
        \assert($references instanceof AdminDocumentReferences);

        foreach (['x', ['x']] as $ids) {
            foreach (['documents' => [], 'posters' => ['posters']] as $field => $arguments) {
                try {
                    $references->list($ids, [], ...$arguments);
                    self::fail('Expected a 422.');
                } catch (UnprocessableEntityHttpException $exception) {
                    self::assertSame(\sprintf('"%s" must be a list of document ids.', $field), $exception->getMessage());
                }
            }
        }
    }
}
