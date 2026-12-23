<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Documents and nodes fields of the back-office node-source form.
 */
final class NodeSourceRelationFieldsFormTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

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

    /**
     * The page holds the current values before Vue.js renders the drawers (script not loaded yet, or failed).
     */
    public function testFormSubmittedBeforeDrawersAreRenderedKeepsRelations(): void
    {
        $block = $this->createSource('BasicBlock');
        $article = $this->createSource('Article');
        $related = $this->createSource('Article')->getNode();
        $docA = $this->createDocument('a');
        $docB = $this->createDocument('b');
        $imageField = self::getContainer()->get(NodeTypes::class)->get('BasicBlock')?->getFieldByName('image');
        $relatedField = self::getContainer()->get(NodeTypes::class)->get('Article')?->getFieldByName('related_article');
        self::assertNotNull($imageField);
        self::assertNotNull($relatedField);
        foreach ([$docB, $docA] as $index => $document) {
            $relation = new NodesSourcesDocuments($block, $document, $imageField);
            $relation->setPosition($index + 1);
            $block->addDocumentsByFields($relation);
        }
        $article->getNode()->addBNode(new NodesToNodes($article->getNode(), $related, $relatedField));
        $this->em()->flush();
        $this->em()->clear();
        $this->login();

        $this->submitUnchanged($block, 'image', [(string) $docB->getId(), (string) $docA->getId()]);
        $this->submitUnchanged($article, 'relatedArticle', [(string) $related->getId()]);

        $this->em()->clear();
        self::assertSame(
            [$docB->getId(), $docA->getId()],
            array_map(
                fn (NodesSourcesDocuments $nsd) => $nsd->getDocument()->getId(),
                $this->em()->getRepository(NodesSourcesDocuments::class)->findBy(['nodeSource' => $block->getId(), 'fieldName' => 'image'], ['position' => 'ASC']),
            ),
        );
        self::assertCount(1, $this->em()->getRepository(NodesToNodes::class)->findBy(['nodeA' => $article->getNode()->getId(), 'nodeB' => $related->getId()]));
    }

    /**
     * Without a placeholder in the node-type, the first country was selected, then saved with the form.
     */
    public function testEmptyCountryStaysEmpty(): void
    {
        $source = $this->createSource('Page');
        $this->login();

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$source->getNode()->getId().'/source/'.$source->getTranslation()->getId());
        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('#edit-node-source-form')->form()->getPhpValues()['source']['country']);
    }

    /**
     * @param list<string> $expected values of the field in the page
     */
    private function submitUnchanged(NodesSources $source, string $field, array $expected): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$source->getNode()->getId().'/source/'.$source->getTranslation()->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#edit-node-source-form')->form();
        self::assertSame($expected, $form->getPhpValues()['source'][$field]);

        $this->client->submit($form);
        self::assertResponseRedirects();
    }

    private function createSource(string $type): NodesSources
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
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_DOCUMENTS', 'ROLE_SUPERADMIN'] as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
