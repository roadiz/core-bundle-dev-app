<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Kernel\ProdRedirectionKernel;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\NodeMoverService;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\RedirectionRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * NodeRedirectionSubscriber only redirects in prod: moving a published page there redirects its former URL to it.
 */
final class NodeRedirectionInProdTest extends KernelTestCase
{
    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected static function getKernelClass(): string
    {
        return ProdRedirectionKernel::class;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Moved nodes first, their new parent last.
        foreach ($this->created as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        parent::tearDown();
    }

    public function testMovingPublishedPageRedirectsItsFormerUrl(): void
    {
        $prefix = 'nrp-'.substr(md5(uniqid('', true)), 0, 10);
        $node = $this->createNode($prefix.'-moved', NodeStatus::PUBLISHED);
        $draft = $this->createNode($prefix.'-draft', NodeStatus::DRAFT);
        $target = $this->createNode($prefix.'-target', NodeStatus::PUBLISHED);
        $mover = self::getContainer()->get(NodeMoverService::class);

        $moved = $mover->moveAndReport(Actor::system(), $node, new LeafMoveInput($target));
        $notRedirected = $mover->moveAndReport(Actor::system(), $draft, new LeafMoveInput($target));

        $previous = array_values($moved->previousPaths);
        self::assertCount(1, $previous);
        $this->em()->clear();
        $repository = self::getContainer()->get(RedirectionRepository::class);
        $redirections = $repository->findByQueries([...$previous, ...array_values($notRedirected->previousPaths)]);
        self::assertSame([$previous[0]], array_map(fn (Redirection $redirection) => $redirection->getQuery(), $redirections));
        self::assertInstanceOf(NodesSources::class, $redirections[0]->getRedirectNodeSource());
        self::assertSame($node->getId(), $redirections[0]->getRedirectNodeSource()->getNode()->getId());
        self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $redirections[0]->getType());
    }

    private function createNode(string $nodeName, NodeStatus $status): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $node = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
        )->getNode();
        $node->setNodeName($nodeName);
        $node->setStatus($status);
        $this->em()->flush();
        $this->created[] = (int) $node->getId();

        return $node;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
