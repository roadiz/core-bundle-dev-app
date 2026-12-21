<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Translations (TranslationManager): created, edited, made default and deleted as in the back-office. Persona::ADMIN
 * holds ROLE_ACCESS_TRANSLATIONS, Persona::EDITOR does not; every back-office user reads them.
 */
final class TranslationsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the names of the translations and tags of a test. */
    private string $token;
    private int $defaultId;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apitr'.bin2hex(random_bytes(5));
        $this->defaultId = (int) $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true])?->getId();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $default = $em->find(Translation::class, $this->defaultId);
        if (null !== $default && !$default->isDefaultTranslation()) {
            static::getContainer()->get(TranslationManager::class)->makeDefault(Actor::system(), $default);
        }
        foreach ($em->getRepository(Translation::class)->findAll() as $translation) {
            if (str_starts_with($translation->getName(), $this->token)) {
                $em->remove($translation);
            }
        }
        $em->flush();
        $this->connection()->executeStatement('DELETE FROM tags WHERE tag_name LIKE ?', [$this->token.'%']);

        parent::tearDown();
    }

    public function testTranslationCrud(): void
    {
        $locale = $this->unusedLocale();
        $default = $this->get('/api/admin/translations/'.$this->defaultId);

        // Without the translations role; invalid values.
        $this->send('POST', '/api/admin/translations', Persona::EDITOR, ['name' => $this->token, 'locale' => $locale]);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/translations', Persona::ADMIN, ['name' => $this->token, 'locale' => 'qq']);
        self::assertSame(['locale'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/translations', Persona::ADMIN, ['name' => $this->token, 'locale' => $default['locale']]);
        self::assertSame(['locale'], array_values(array_unique(array_column(self::assertProblemJson(422)['violations'], 'propertyPath'))));
        $this->send('POST', '/api/admin/translations', Persona::ADMIN, ['name' => '  ', 'locale' => $locale]);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // A read-only token only dry runs.
        $body = ['name' => ' '.$this->token.' Lang ', 'locale' => $locale, 'available' => false];
        $this->send('POST', '/api/admin/translations', Persona::ADMIN, $body, readOnly: true);
        self::assertProblemJson(403);
        $response = $this->send('POST', '/api/admin/translations?dryRun=1', Persona::ADMIN, $body, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($locale, $response->toArray()['changes']['translations/new/locale']['to'] ?? null);
        self::assertSame(0, $this->stored());

        $response = $this->send('POST', '/api/admin/translations', Persona::ADMIN, $body);
        self::assertResponseStatusCodeSame(201);
        $translation = $response->toArray();
        self::assertSame([$this->token.' Lang', $locale, false, false], [$translation['name'], $translation['locale'], $translation['available'], $translation['defaultTranslation']]);
        $uri = '/api/admin/translations/'.$translation['id'];

        // Readable by every back-office user, written with the translations role only.
        $this->send('GET', $uri, Persona::EDITOR);
        self::assertResponseIsSuccessful();
        $this->send('PATCH', $uri, Persona::EDITOR, ['name' => $this->token.' Editor']);
        self::assertProblemJson(403);

        // Concurrency, dry run, merge-patch (an override locale is 10 characters at most).
        $override = substr($this->token, -8);
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['overrideLocale' => $override]);
        self::assertSame([['translations/'.$translation['id'].'/overrideLocale' => ['from' => null, 'to' => $override]], []], [$response->toArray()['changes'], $response->toArray()['warnings']]);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['overrideLocale' => $override, 'defaultTranslation' => true], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$override, false], [$response->toArray()['overrideLocale'], $response->toArray()['defaultTranslation']]);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['name' => $this->token.' Stale'], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['name' => null]);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', '/api/admin/translations/'.$this->defaultId, Persona::ADMIN, ['available' => false]);
        self::assertSame(['available'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // Made default once available; the former default is not any more.
        $this->send('POST', $uri.'/make_default', Persona::ADMIN);
        self::assertSame(['available'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['available' => true]);
        $this->send('POST', $uri.'/make_default', Persona::EDITOR);
        self::assertProblemJson(403);
        $this->send('POST', $uri.'/make_default', Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);
        $response = $this->send('POST', $uri.'/make_default?dryRun=1', Persona::ADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['from' => false, 'to' => true], $response->toArray()['changes']['translations/'.$translation['id'].'/defaultTranslation']);
        $response = $this->send('POST', $uri.'/make_default', Persona::ADMIN, [], ['If-Match' => $this->etag($uri)]);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($response->toArray()['defaultTranslation']);
        self::assertFalse($this->get('/api/admin/translations/'.$this->defaultId)['defaultTranslation']);

        // The default translation cannot be deleted.
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertProblemJson(422);
        $this->send('POST', '/api/admin/translations/'.$this->defaultId.'/make_default', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);

        // The history of the translation (TranslationManager logs each write with it); deleted by a dry run first.
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));
        $this->send('DELETE', $uri, Persona::EDITOR);
        self::assertProblemJson(403);
        $response = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['from' => $locale, 'to' => null], $response->toArray()['changes']['translations/'.$translation['id'].'/locale']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        $this->send('GET', $uri, Persona::ADMIN);
        self::assertProblemJson(404);
        self::assertSame(0, $this->stored());
    }

    /**
     * ROLE_ACCESS_TRANSLATIONS is an administration role by default (`roadiz_api.admin.administration_roles`): a token
     * without administration still reads translations, but writes none, even in a batch (rolled back), nor dry runs.
     */
    public function testTokenWithoutAdministrationIsRefused(): void
    {
        $secret = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $request = function (string $method, string $uri, array $body = []) use ($secret): void {
            $options = ['auth_bearer' => $secret];
            if ('GET' !== $method && 'DELETE' !== $method) {
                $options['json'] = $body;
                $options['headers'] = ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json'];
            }
            self::createClient()->request($method, $uri, $options);
        };
        $item = '/api/admin/translations/'.$this->defaultId;

        $request('GET', '/api/admin/translations');
        self::assertResponseIsSuccessful();
        $request('GET', $item);
        self::assertResponseIsSuccessful();
        foreach (['/api/admin/translations', '/api/admin/translations?dryRun=1'] as $uri) {
            $request('POST', $uri, ['name' => $this->token, 'locale' => $this->unusedLocale()]);
            self::assertProblemJson(403);
        }
        $request('PATCH', $item, ['name' => $this->token]);
        self::assertProblemJson(403);
        $request('POST', $item.'/make_default');
        self::assertProblemJson(403);
        $request('DELETE', $item.'?dryRun=1');
        self::assertProblemJson(403);

        // In a batch: the tag created first is rolled back.
        self::createClient()->request('POST', '/api/admin/batch', ['auth_bearer' => $secret, 'json' => ['operations' => [
            ['method' => 'POST', 'path' => '/api/admin/tags', 'body' => ['tagName' => $this->token.'tag']],
            ['method' => 'POST', 'path' => '/api/admin/translations', 'body' => ['name' => $this->token, 'locale' => $this->unusedLocale()]],
        ]]]);
        self::assertSame(1, self::assertProblemJson(403)['operationIndex'] ?? null);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name LIKE ?', [$this->token.'%']));
        self::assertSame(0, $this->stored());
    }

    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method && 'GET' !== $method) {
            $options['json'] = $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }
        $response = self::createClient()->request($method, $uri, $options);
        $response->getContent(false);

        return $response;
    }

    private function get(string $uri): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function unusedLocale(): string
    {
        $used = $this->connection()->fetchFirstColumn('SELECT locale FROM translations');
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);

        return $locale;
    }

    private function stored(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM translations WHERE name LIKE ?', [$this->token.'%']);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
