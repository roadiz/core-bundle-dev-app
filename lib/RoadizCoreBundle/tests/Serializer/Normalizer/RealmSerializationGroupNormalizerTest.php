<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Serializer\Normalizer;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use RZ\Roadiz\CoreBundle\Serializer\Normalizer\RealmSerializationGroupNormalizer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Serialization groups granted by the realm of a node-source must not reach the
 * node-sources nested in it: each one is evaluated for its own realms.
 */
final class RealmSerializationGroupNormalizerTest extends TestCase
{
    public function testGrantedGroupsDoNotPropagateToNestedNodeSources(): void
    {
        $translation = new Translation();
        $parent = new NodesSources(new Node(), $translation);
        $nested = new NodesSources(new Node(), $translation);
        $nestedWithRealm = new NodesSources(new Node(), $translation);

        $parentRealm = (new Realm())->setSerializationGroup('parent_secret');
        $nestedRealm = (new Realm())->setSerializationGroup('nested_secret');
        $realms = [spl_object_id($parent->getNode()) => [$parentRealm], spl_object_id($nestedWithRealm->getNode()) => [$nestedRealm]];
        $repository = $this->getMockBuilder(ObjectRepository::class)
            ->addMethods(['findByNodeWithSerializationGroup', 'countWithSerializationGroup'])
            ->getMockForAbstractClass();
        $repository->method('findByNodeWithSerializationGroup')->willReturnCallback(fn (Node $node) => $realms[spl_object_id($node)] ?? []);
        $repository->method('countWithSerializationGroup')->willReturn(2);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);
        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturn(true);

        $inner = new class([spl_object_id($parent) => [$nested, $nestedWithRealm]]) implements NormalizerInterface, NormalizerAwareInterface {
            use NormalizerAwareTrait;

            public function __construct(private readonly array $children)
            {
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                return [
                    'groups' => $context['groups'] ?? [],
                    'children' => array_map(
                        fn (NodesSources $child) => $this->normalizer->normalize($child, $format, $context),
                        $this->children[spl_object_id($data)] ?? []
                    ),
                ];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof NodesSources;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        };

        $serializer = new Serializer([
            new RealmSerializationGroupNormalizer(
                $security,
                new RealmResolver($registry, $security, new TagAwareAdapter(new ArrayAdapter())),
                new Stopwatch(),
            ),
            $inner,
        ]);

        $data = $serializer->normalize($parent, 'json', ['groups' => ['nodes_sources']]);

        self::assertSame(['nodes_sources', 'parent_secret'], $data['groups']);
        self::assertSame(['nodes_sources'], $data['children'][0]['groups']);
        self::assertSame(['nodes_sources', 'nested_secret'], $data['children'][1]['groups']);
    }
}
