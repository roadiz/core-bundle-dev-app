<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\State;

use ApiPlatform\Metadata\Get;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\State\AdminGroupContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminGroupPager;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A group too large to compute (422 of its contributor) does not fail the list of groups: it is
 * returned with a null total and an error. Requested alone, it stays a 422.
 */
final class AdminGroupPagerTest extends TestCase
{
    public function testTooLargeGroupIsAnErrorInTheList(): void
    {
        self::assertSame([
            ['key' => 'small', 'label' => 'Small', 'total' => 1, 'items' => [['id' => 1]], 'next' => null],
            ['key' => 'large', 'label' => 'Large', 'total' => null, 'items' => [], 'next' => null, 'error' => 'Too large.'],
        ], $this->groups([]));
    }

    public function testTooLargeGroupRequestedAloneIs422(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->groups(['group' => 'large']);
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return list<array<string, mixed>>
     */
    private function groups(array $filters): array
    {
        $pager = new AdminGroupPager($this->createStub(UrlGeneratorInterface::class));
        $contributors = [self::contributor('small', 'Small'), self::contributor('large', 'Large')];

        return $pager->groups(new Get(name: 'test_usage'), $filters, $contributors, function (AdminGroupContributorInterface $contributor): array {
            if ('large' === $contributor->getKey()) {
                throw new UnprocessableEntityHttpException('Too large.');
            }

            return [[['id' => 1]], 1];
        }, [], 'usage');
    }

    private static function contributor(string $key, string $label): AdminGroupContributorInterface
    {
        return new readonly class($key, $label) implements AdminGroupContributorInterface {
            public function __construct(private string $key, private string $label)
            {
            }

            #[\Override]
            public function getKey(): string
            {
                return $this->key;
            }

            #[\Override]
            public function getLabel(): string
            {
                return $this->label;
            }
        };
    }
}
