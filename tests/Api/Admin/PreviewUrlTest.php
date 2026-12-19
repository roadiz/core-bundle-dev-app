<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/node_sources/{id}/preview-url`, and the back-office preview redirect sharing
 * its URL generation (PreviewUrlGenerator).
 */
final class PreviewUrlTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testPreviewUrlCarriesPreviewJwt(): void
    {
        $response = self::createClient()->request('GET', $this->uri($this->sourceId('Page level 3')), [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        $data = $response->toArray();
        self::assertSame(['@context', '@id', '@type', 'id', 'url', 'expiresAt'], array_keys($data));

        $payload = $this->previewJwtPayload($data['url']);
        self::assertSame((new \DateTimeImmutable('@'.$payload['exp']))->format(\DateTimeInterface::ATOM), $data['expiresAt']);
        self::assertGreaterThan(time(), $payload['exp']);
        self::assertSame([self::getContainer()->get(PreviewResolverInterface::class)->getRequiredRole()], $payload['roles']);
    }

    /**
     * READ refused (chroot, roles) or unknown node-source, and a node-source without URL: 404.
     */
    public function testUnreadableOrUnreachableIsNotFound(): void
    {
        foreach ([
            [$this->sourceId('Page level 1'), Persona::EDITOR_CHROOTED],
            [$this->sourceId('Page level 3'), Persona::BACKEND_MINIMAL],
            [\PHP_INT_MAX, Persona::EDITOR],
            [$this->sourceId('Hero block'), Persona::EDITOR],
        ] as [$id, $persona]) {
            self::createClient()->request('GET', $this->uri($id), ['auth_bearer' => self::personaApiToken($persona)['secret']]);
            self::assertProblemJson(404);
        }
    }

    /**
     * A read-only token, and a chrooted editor even inside its chroot: 403, no preview JWT issued.
     */
    public function testReadOnlyTokenAndChrootedUserAreRefused(): void
    {
        $uri = $this->uri($this->sourceId('Page level 3'));
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);
        self::assertProblemJson(403);

        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR_CHROOTED)['secret']]);
        self::assertProblemJson(403);
    }

    /**
     * Only a personal token: the preview JWT it hands out does not authenticate on /api/admin.
     */
    public function testPreviewJwtIsRefused(): void
    {
        $uri = $this->uri($this->sourceId('Page level 3'));
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        parse_str((string) parse_url($response->toArray()['url'], \PHP_URL_QUERY), $query);
        self::assertIsString($query['token'] ?? null);

        foreach ([$query['token'], self::credential(CredentialPersona::PREVIEW_JWT), self::credential(CredentialPersona::FULL_JWT)] as $jwt) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => $jwt]);
            self::assertProblemJson(401);
        }
    }

    public function testBackofficePreviewRedirect(): void
    {
        $browser = self::createClient()->getKernelBrowser();
        self::loginPersona($browser, Persona::EDITOR);

        $browser->request('GET', '/rz-admin/nodes/source/preview-redirect/'.$this->sourceId('Page level 3'));
        self::assertResponseRedirects();
        $this->previewJwtPayload((string) $browser->getResponse()->headers->get('Location'));

        $browser->request('GET', '/rz-admin/nodes/source/preview-redirect/'.$this->sourceId('Hero block'));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array<string, mixed> payload of the preview JWT of a preview URL
     */
    private function previewJwtPayload(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame('1', $query['_preview'] ?? null);
        self::assertIsString($query['token'] ?? null);

        return self::getContainer()->get(JWTTokenManagerInterface::class)->parse($query['token']);
    }

    private function uri(int $sourceId): string
    {
        return '/api/admin/node_sources/'.$sourceId.'/preview-url';
    }

    private function sourceId(string $title): int
    {
        return (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            "SELECT ns.id FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id WHERE ns.title = ? AND t.locale = 'en'",
            [$title],
        );
    }
}
