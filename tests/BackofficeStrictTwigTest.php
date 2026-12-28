<?php

declare(strict_types=1);

namespace App\Tests;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The back-office layout never reads an undefined variable: a bundle or project may enable `twig.strict_variables`.
 */
final class BackofficeStrictTwigTest extends WebTestCase
{
    use PersonaClientTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'dashboard' => ['/rz-admin'];
        yield 'tokens' => ['/rz-admin/api/tokens'];
        yield 'add form' => ['/rz-admin/redirections/add'];
        yield 'folder list' => ['/rz-admin/folders'];
        yield 'attribute group list' => ['/rz-admin/attributes/groups'];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testLayoutRendersWithStrictVariables(string $path): void
    {
        $client = self::createClient();
        $client->catchExceptions(false);
        self::loginPersona($client, Persona::SUPERADMIN);
        self::getContainer()->get('twig')->enableStrictVariables();

        $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#user-panel-container');
    }
}
