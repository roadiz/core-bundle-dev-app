<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSArticle;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * An indexed field reserved to a non-default serialization group (realm_a_secret) must not be
 * filterable by visitors who cannot read it: a filter would reveal its value one guess at a time.
 */
final class ApiReservedFieldFilterTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private ?int $nodeId = null;

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->nodeId) {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            $node = $em->find(Node::class, $this->nodeId);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testAnonymousCannotFilterOnReservedField(): void
    {
        $secret = 'reserved-'.bin2hex(random_bytes(8));
        $title = 'reserved-field-article-'.uniqid();
        $this->createPublishedArticle($title, $secret);

        // Unrelated guesses must not narrow the listing.
        self::assertSame(1, $this->countArticles($title, ['realmASecret' => 'wrong-guess']));
        self::assertSame(1, $this->countArticles($title, ['realmASecret' => $secret]));
        self::assertSame(1, $this->countArticles($title, ['not' => ['realmASecret' => $secret]]));
        self::assertSame(1, $this->countArticles($title, ['not' => ['realmASecret' => 'wrong-guess']]));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function countArticles(string $title, array $query): ?int
    {
        $response = static::createClient()->request('GET', '/api/articles', ['query' => ['title' => $title, ...$query]]);
        self::assertResponseIsSuccessful();
        $data = $response->toArray(false);
        foreach ($data['hydra:member'] ?? [] as $member) {
            self::assertArrayNotHasKey('realmASecret', $member);
        }

        return $data['hydra:totalItems'] ?? null;
    }

    private function createPublishedArticle(string $title, string $secret): void
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Article');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
        );
        self::assertInstanceOf(NSArticle::class, $source);
        $source->setTitle($title);
        $source->setRealmASecret($secret);
        $source->setPublishedAt(new \DateTime('-1 day'));
        $source->getNode()->setStatus(NodeStatus::PUBLISHED);
        $container->get(EntityManagerInterface::class)->flush();
        $this->nodeId = (int) $source->getNode()->getId();
    }
}
