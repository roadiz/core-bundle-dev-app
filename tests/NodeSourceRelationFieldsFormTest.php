<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Submitting documents and nodes fields from the back-office node-source form replaces the stored relations.
 */
final class NodeSourceRelationFieldsFormTest extends WebTestCase
{
    use DoctrineTrait;

    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testSubmittedDocumentsAndNodesReplaceExistingRelations(): void
    {
        $source = $this->createArticle();
        $first = $this->createArticle()->getNode();
        $second = $this->createArticle()->getNode();
        $stale = $this->createArticle()->getNode();
        $docA = $this->createDocument('a');
        $docB = $this->createDocument('b');
        $docStale = $this->createDocument('stale');

        $imagesField = self::getContainer()->get(NodeTypes::class)->get('Article')?->getFieldByName('images');
        $relatedField = self::getContainer()->get(NodeTypes::class)->get('Article')?->getFieldByName('related_article');
        self::assertNotNull($imagesField);
        self::assertNotNull($relatedField);
        $source->addDocumentsByFields(new NodesSourcesDocuments($source, $docStale, $imagesField));
        $source->getNode()->addBNode(new NodesToNodes($source->getNode(), $stale, $relatedField));
        $this->em()->flush();
        $this->em()->clear();

        $this->login();
        $url = '/rz-admin/nodes/edit/'.$source->getNode()->getId().'/source/'.$source->getTranslation()->getId();
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="source[_token]"]')->attr('value');

        $this->client->request('POST', $url, ['source' => [
            '_token' => $token,
            'base' => ['title' => 'relations-'.uniqid()],
            'images' => [
                ['document' => $docB->getId(), 'hotspot' => '{"x":0.25,"y":0.75}', 'imageCropAlignment' => 'top-left'],
                ['document' => $docA->getId()],
            ],
            'relatedArticle' => [$second->getId(), $first->getId()],
        ]]);
        self::assertResponseRedirects();

        $this->em()->clear();
        $documents = $this->em()->getRepository(NodesSourcesDocuments::class)->findBy(
            ['nodeSource' => $source->getId(), 'fieldName' => 'images'],
            ['position' => 'ASC'],
        );
        self::assertSame(
            [[$docB->getId(), 0.0, ['x' => 0.25, 'y' => 0.75], 'top-left'], [$docA->getId(), 1.0, null, null]],
            array_map(fn (NodesSourcesDocuments $nsd) => [
                $nsd->getDocument()->getId(),
                $nsd->getPosition(),
                $nsd->getHotspot(),
                $nsd->getImageCropAlignment(),
            ], $documents),
        );

        $nodes = $this->em()->getRepository(NodesToNodes::class)->findBy(
            ['nodeA' => $source->getNode()->getId(), 'fieldName' => 'related_article'],
            ['position' => 'ASC'],
        );
        self::assertSame(
            [[$second->getId(), 0.0], [$first->getId(), 1.0]],
            array_map(fn (NodesToNodes $ntn) => [$ntn->getNodeB()->getId(), $ntn->getPosition()], $nodes),
        );
    }

    /**
     * The page holds the current values before Vue.js renders the drawers (script not loaded yet, or failed).
     */
    public function testFormSubmittedBeforeDrawersAreRenderedKeepsRelations(): void
    {
        $source = $this->createArticle();
        $related = $this->createArticle()->getNode();
        $docA = $this->createDocument('a');
        $docB = $this->createDocument('b');
        $nodeType = self::getContainer()->get(NodeTypes::class)->get('Article');
        $imagesField = $nodeType?->getFieldByName('images');
        $relatedField = $nodeType?->getFieldByName('related_article');
        self::assertNotNull($imagesField);
        self::assertNotNull($relatedField);
        $source->addDocumentsByFields((new NodesSourcesDocuments($source, $docB, $imagesField))
            ->setPosition(1)
            ->setHotspot(['x' => 0.25, 'y' => 0.75])
            ->setImageCropAlignment('top-left'));
        $source->addDocumentsByFields((new NodesSourcesDocuments($source, $docA, $imagesField))->setPosition(2));
        $source->getNode()->addBNode(new NodesToNodes($source->getNode(), $related, $relatedField));
        $this->em()->flush();
        $this->em()->clear();

        $this->login();
        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$source->getNode()->getId().'/source/'.$source->getTranslation()->getId());
        self::assertResponseIsSuccessful();
        $values = $crawler->filter('#edit-node-source-form')->form()->getPhpValues()['source'];
        self::assertSame([
            ['document' => (string) $docB->getId(), 'hotspot' => '{"x":0.25,"y":0.75}', 'imageCropAlignment' => 'top-left'],
            ['document' => (string) $docA->getId(), 'hotspot' => 'null', 'imageCropAlignment' => ''],
        ], $values['images']);
        self::assertSame([(string) $related->getId()], $values['relatedArticle']);

        $this->client->submit($crawler->filter('#edit-node-source-form')->form());
        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame(
            [[$docB->getId(), ['x' => 0.25, 'y' => 0.75], 'top-left'], [$docA->getId(), null, null]],
            array_map(
                fn (NodesSourcesDocuments $nsd) => [$nsd->getDocument()->getId(), $nsd->getHotspot(), $nsd->getImageCropAlignment()],
                $this->em()->getRepository(NodesSourcesDocuments::class)->findBy(['nodeSource' => $source->getId(), 'fieldName' => 'images'], ['position' => 'ASC']),
            ),
        );
        self::assertCount(1, $this->em()->getRepository(NodesToNodes::class)->findBy(['nodeA' => $source->getNode()->getId(), 'nodeB' => $related->getId()]));
    }

    /**
     * Without a placeholder in the node-type, the first country was selected, then saved with the form.
     */
    public function testEmptyCountryStaysEmpty(): void
    {
        $source = $this->createArticle('Page');
        $this->login();

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$source->getNode()->getId().'/source/'.$source->getTranslation()->getId());
        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('#edit-node-source-form')->form()->getPhpValues()['source']['country']);
    }

    private function createArticle(string $type = 'Article'): NodesSources
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get($type);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function createDocument(string $suffix): Document
    {
        $document = (new Document())
            ->setFilename('relation-'.$suffix.'-'.uniqid().'.jpg')
            ->setMimeType('image/jpeg')
            ->setFolder('relations');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername('relations-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_SUPERADMIN']);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }
}
