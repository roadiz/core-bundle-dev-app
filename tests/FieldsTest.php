<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSFields;
use App\GeneratedEntity\Repository\NSFieldsRepository;

/*
 * This test case requires a running database server and FieldsStory fixtures.
 */
class FieldsTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testFixtureCoversMigratedColumns(): void
    {
        $fields = static::getContainer()->get(NSFieldsRepository::class)->findOneBy(['title' => 'Fields test node']);

        $this->assertInstanceOf(NSFields::class, $fields);
        $this->assertNotEmpty($fields->getLongText());
        $this->assertInstanceOf(\DateTime::class, $fields->getDate());
        $this->assertInstanceOf(\DateTime::class, $fields->getDatetime());
    }

    public function testCollection(): void
    {
        static::createClient()->request('GET', '/api/fields');

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains([
            '@id' => '/api/fields',
            '@type' => 'hydra:Collection',
            'hydra:totalItems' => 1,
        ]);
    }
}
