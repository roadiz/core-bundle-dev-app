<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\State;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\State\ProviderInterface;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\State\AdminEtag;
use RZ\Roadiz\ApiBundle\Admin\State\AdminItem;
use RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource\ValidResource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class AdminEtagTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function headers(): iterable
    {
        // The items normalize as {"a":1}.
        $current = '"'.substr(strtr(base64_encode(hash('sha256', '{"a":1}', true)), '+/', '-_'), 0, 22).'"';

        yield 'no header' => [null, true];
        yield 'current' => [$current, true];
        yield 'weakened, in a list' => ['"other", W/'.$current, true];
        yield 'any' => ['*', true];
        yield 'stale' => ['"stale"', false];
    }

    /**
     * @dataProvider headers
     */
    public function testIfMatch(?string $header, bool $passes): void
    {
        if (!$passes) {
            $this->expectException(PreconditionFailedHttpException::class);
        }

        $this->etag(new \stdClass())->assertIfMatch($this->patch(), ['id' => 1], ['request' => $this->request($header)]);
        $this->addToAssertionCount(1);
    }

    public function testGoneItemFailsThePrecondition(): void
    {
        $this->expectException(PreconditionFailedHttpException::class);
        $this->expectExceptionMessage('no longer exists');

        $this->etag(null)->assertIfMatch($this->patch(), ['id' => 1], ['request' => $this->request('*')]);
    }

    public function testIgnoredPropertiesAreLeftOutOfTheHash(): void
    {
        $etag = $this->etag(new \stdClass(), ['a' => 1, 'signedUrl' => 'https://example.com/?_expiration='.time()]);
        $get = new Get(name: 'admin_get', class: ValidResource::class, extraProperties: ['roadiz_api.etag' => ['item' => 'admin_get', 'ignore' => ['signedUrl']]]);

        self::assertSame($etag->of(new \stdClass(), $get), $this->etag(new \stdClass())->of(new \stdClass(), $get->withExtraProperties([])));
    }

    private function patch(): Patch
    {
        return new Patch(name: 'admin_patch', class: ValidResource::class, extraProperties: ['roadiz_api.etag' => ['item' => 'admin_get']]);
    }

    private function request(?string $ifMatch): Request
    {
        $request = Request::create('/api/admin/things/1', 'PATCH');
        if (null !== $ifMatch) {
            $request->headers->set('If-Match', $ifMatch);
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $normalized
     */
    private function etag(?object $item, array $normalized = ['a' => 1]): AdminEtag
    {
        $factory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $factory->method('create')->willReturn(new ResourceMetadataCollection(ValidResource::class, [
            (new ApiResource())->withOperations(new Operations([
                'admin_get' => new Get(name: 'admin_get', class: ValidResource::class, uriVariables: ['id' => 'id']),
            ])),
        ]));
        $provider = $this->createStub(ProviderInterface::class);
        $provider->method('provide')->willReturn($item);
        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturn($normalized);

        return new AdminEtag($factory, $normalizer, new AdminItem($factory, $provider));
    }
}
