<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use App\Tests\Helper\IdResettingUser;
use Doctrine\ORM\Events;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesPreUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeFieldRelationWriter;
use RZ\Roadiz\CoreBundle\Node\NodeTranslator;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The back-office node-source and SEO forms save through NodesSourcesUpdater: violations are reported on the
 * fields, only the fields shown are saved, and an invalid submission writes nothing.
 */
final class NodesSourcesFormTest extends WebTestCase
{
    use DoctrineTrait;
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'];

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

    public function testEditSavesThroughUpdaterOnce(): void
    {
        $source = $this->createSource('Article');
        $preUpdated = self::collectEvents(NodesSourcesPreUpdatedEvent::class);
        $updated = self::collectEvents(NodesSourcesUpdatedEvent::class);
        $this->login([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']);

        $crawler = $this->client->request('GET', $this->editUrl($source));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#edit-node-source-form')->form();
        $form['source[base][title]'] = 'Edited title';
        $form['source[content]'] = 'Edited content';
        $this->client->submit($form);
        self::assertResponseRedirects();

        $source = $this->reload($source);
        self::assertSame('Edited title', $source->getTitle());
        self::assertSame('Edited content', $source->getContent());
        self::assertCount(1, $preUpdated);
        self::assertCount(1, $updated);
    }

    public function testInvalidAjaxSubmissionReportsFieldErrorsAndWritesNothing(): void
    {
        $source = $this->createSource('Page');
        $this->login([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']);

        $crawler = $this->client->request('GET', $this->editUrl($source));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#edit-node-source-form')->form();
        $form['source[overTitle]'] = 'Over title';
        $this->client->xmlHttpRequest('POST', $this->editUrl($source), $form->getPhpValues());

        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('fail', $response['status']);
        self::assertArrayHasKey('subTitle', $response['errors'], 'The required sub-title is reported on its field.');
        self::assertArrayNotHasKey('overTitle', $response['errors']);
        $this->em()->flush();
        self::assertNull($this->reload($source)->getOverTitle());
    }

    public function testUnpublishedAtBeforePublishedAtIsReportedOnItsField(): void
    {
        $source = $this->createSource('Article');
        $this->login([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']);

        $form = $this->client->request('GET', $this->editUrl($source))->filter('#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        $values['source']['base']['publishedAt'] = ['date' => '2026-01-02', 'time' => ['hour' => '10', 'minute' => '0']];
        $values['source']['base']['unpublishedAt'] = ['date' => '2026-01-01', 'time' => ['hour' => '10', 'minute' => '0']];
        $this->client->xmlHttpRequest('POST', $this->editUrl($source), $values);

        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('unpublishedAt', $response['errors']['base'] ?? []);
        $this->em()->flush();
        self::assertNull($this->reload($source)->getUnpublishedAt());
    }

    /**
     * A cleared field or a relation emptied of its last item is saved as cleared.
     */
    public function testClearedFieldsAreSaved(): void
    {
        $source = $this->createSource('Article');
        $document = $this->createDocument();
        $related = $this->createSource('Article')->getNode();
        $article = static::getContainer()->get(DecoratedNodeTypes::class)->get('Article');
        self::assertNotNull($article);
        $writer = static::getContainer()->get(NodeFieldRelationWriter::class);
        $writer->replaceDocuments($source, $article->getFieldByName('images') ?? throw new \LogicException(), [['document' => $document, 'hotspot' => null, 'imageCropAlignment' => null]]);
        $writer->replaceNodes($source->getNode(), $article->getFieldByName('related_article') ?? throw new \LogicException(), [$related]);
        $source->setContent('Content');
        $source->setUnpublishedAt(new \DateTime('+1 month'));
        $this->em()->flush();
        $this->login([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']);

        $form = $this->client->request('GET', $this->editUrl($source))->filter('#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        $values['source']['content'] = '';
        $values['source']['base']['unpublishedAt'] = ['date' => '', 'time' => ['hour' => '', 'minute' => '']];
        // Removing the last item of a relation field removes its inputs from the POST.
        unset($values['source']['images'], $values['source']['relatedArticle']);
        $this->client->request('POST', $this->editUrl($source), $values);
        self::assertResponseRedirects();

        $source = $this->reload($source);
        self::assertNull($source->getContent());
        self::assertNull($source->getUnpublishedAt());
        self::assertSame([], $source->getImages());
        self::assertSame([], $source->getRelatedArticleSources());
    }

    /**
     * The form goes through the node-type rule of a nodes field: an added node of another node-type is reported,
     * an existing one is kept.
     */
    public function testAddedNodesAreCheckedAgainstAllowedNodeTypes(): void
    {
        $source = $this->createSource('Article');
        $page = $this->createSource('Page')->getNode();
        $otherPage = $this->createSource('Page')->getNode();
        $related = $this->createSource('Article')->getNode();
        $article = static::getContainer()->get(DecoratedNodeTypes::class)->get('Article');
        self::assertNotNull($article);
        static::getContainer()->get(NodeFieldRelationWriter::class)->replaceNodes($source->getNode(), $article->getFieldByName('related_article') ?? throw new \LogicException(), [$page]);
        $this->em()->flush();
        $this->login([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']);

        $values = $this->client->request('GET', $this->editUrl($source))->filter('#edit-node-source-form')->form()->getPhpValues();
        $values['source']['relatedArticle'] = [(string) $page->getId(), (string) $otherPage->getId()];
        $this->client->xmlHttpRequest('POST', $this->editUrl($source), $values);
        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('relatedArticle', $response['errors']);

        $values['source']['relatedArticle'] = [(string) $page->getId(), (string) $related->getId()];
        $this->client->request('POST', $this->editUrl($source), $values);
        self::assertResponseRedirects();
        self::assertSame(
            [$page->getId(), $related->getId()],
            array_map(fn (Node $item) => $item->getId(), static::getContainer()->get(AllStatusesNodeRepository::class)->findByNodeAndField($this->reload($source)->getNode(), $article->getFieldByName('related_article') ?? throw new \LogicException())),
        );
    }

    /**
     * A cleared many-to-one reaches the input: as the field is required, it is reported.
     */
    public function testClearedManyToOneIsChecked(): void
    {
        $user = $this->createUser();
        $source = $this->createSource('Page');
        $source->setMainUser($user);
        $this->em()->flush();
        $this->login([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']);

        $form = $this->client->request('GET', $this->editUrl($source))->filter('#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        unset($values['source']['mainUser']);
        $this->client->xmlHttpRequest('POST', $this->editUrl($source), $values);

        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('mainUser', $response['errors']);
    }

    /**
     * A reference whose id is reset by a clone is shown, kept by an unchanged save, changed and cleared.
     */
    public function testManyToOneResettingItsIdOnCloneIsSaved(): void
    {
        [$user, $other] = [$this->createUser(), $this->createUser()];
        $source = $this->createSource('Page');
        $source->setMainUser($user);
        $this->em()->flush();
        $this->login([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_USERS']);
        // Page fields are required in the dev app; the bag is reset between requests.
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::REQUEST, function (): void {
            foreach (static::getContainer()->get(DecoratedNodeTypes::class)->get('Page')?->getFields() ?? [] as $field) {
                $field->setRequired(false);
            }
        });

        $listener = IdResettingUser::listenTo($this->em());
        $crawler = $this->client->request('GET', $this->editUrl($source));
        self::assertResponseIsSuccessful();
        $this->em()->getEventManager()->removeEventListener(Events::postLoad, $listener);
        // The drawer posts back the ids it is given.
        $items = json_decode((string) $crawler->filter('.form-col-mainUser [data-initial-items]')->attr('data-initial-items'), true, flags: \JSON_THROW_ON_ERROR);
        $values = $crawler->filter('#edit-node-source-form')->form()->getPhpValues();
        foreach ([[$items, $user->getId()], [[(string) $other->getId()], $other->getId()], [[], null]] as [$posted, $expected]) {
            $values['source']['mainUser'] = $posted;
            $this->client->request('POST', $this->editUrl($source), $values);
            self::assertResponseRedirects();
            self::assertSame($expected, $this->reload($source)->getMainUser()?->getId());
        }
    }

    public function testFieldsActorCannotViewAreKept(): void
    {
        $source = $this->createSource('Article');
        $document = $this->createDocument();
        $images = static::getContainer()->get(DecoratedNodeTypes::class)->get('Article')?->getFieldByName('images');
        self::assertNotNull($images);
        static::getContainer()->get(NodeFieldRelationWriter::class)->replaceDocuments($source, $images, [['document' => $document, 'hotspot' => null, 'imageCropAlignment' => null]]);
        $this->em()->flush();
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', $this->editUrl($source));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name^="source[images]"]'), 'Documents fields require ROLE_ACCESS_DOCUMENTS.');
        $form = $crawler->filter('#edit-node-source-form')->form();
        $form['source[content]'] = 'Edited content';
        $this->client->submit($form);
        self::assertResponseRedirects();

        $source = $this->reload($source);
        self::assertSame('Edited content', $source->getContent());
        self::assertCount(1, $source->getImages());
    }

    public function testBaseFieldsAreLockedWithoutEditBaseContent(): void
    {
        $source = $this->createSource('Article');
        $source->setTitle('Chroot title');
        $this->em()->flush();
        // A chrooted user edits the content of its chroot, not its title.
        $this->login(self::ROLES, $source->getNode());

        $crawler = $this->client->request('GET', $this->editUrl($source));
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="source[_token]"]')->attr('value');
        $this->client->request('POST', $this->editUrl($source), ['source' => [
            '_token' => $token,
            'base' => ['title' => 'Forged title'],
            'content' => 'Edited content',
        ]]);
        self::assertResponseRedirects();

        $source = $this->reload($source);
        self::assertSame('Chroot title', $source->getTitle());
        self::assertSame('Edited content', $source->getContent());
    }

    /**
     * The SEO form only checks its own fields: missing required content does not block it.
     */
    public function testSeoFormSavesThroughUpdater(): void
    {
        $source = $this->createSource('Page');
        $preUpdated = self::collectEvents(NodesSourcesPreUpdatedEvent::class);
        $updated = self::collectEvents(NodesSourcesUpdatedEvent::class);
        $this->login(self::ROLES);
        $url = sprintf('/rz-admin/nodes/edit/%s/seo/%s', $source->getNode()->getId(), $source->getTranslation()->getId());

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#edit-seo-form')->form();
        $form['node_source_seo[metaDescription]'] = 'Too short';
        $crawler = $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('longer than 20 characters', $crawler->filter('#edit-seo-form')->text());
        self::assertSame('', $this->reload($source)->getMetaDescription());

        $form = $crawler->filter('#edit-seo-form')->form();
        $form['node_source_seo[metaTitle]'] = '  SEO title ';
        $form['node_source_seo[metaDescription]'] = '';
        $this->client->submit($form);
        self::assertResponseRedirects();

        self::assertSame('SEO title', $this->reload($source)->getMetaTitle());
        self::assertCount(1, $preUpdated);
        self::assertCount(1, $updated);
    }

    public function testTranslationRemovalGoesThroughUpdater(): void
    {
        $source = $this->createSource('Article');
        $translation = (new Translation())->setName('ns-form-'.uniqid())->setLocale($this->unusedLocale())->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        $this->created[] = [Translation::class, (int) $translation->getId()];
        static::getContainer()->get(NodeTranslator::class)->translateNode(null, $translation, $source->getNode());
        $this->em()->flush();
        $translated = $source->getNode()->getNodeSourcesByTranslation($translation)->first();
        self::assertInstanceOf(NodesSources::class, $translated);
        $deleted = self::collectEvents(NodesSourcesDeletedEvent::class);
        $this->login([...self::ROLES, 'ROLE_ACCESS_NODES_DELETE']);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/source/delete/'.$translated->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('article.content-delete form')->form());
        self::assertResponseRedirects($this->editUrl($source));
        self::assertCount(1, $deleted);
        $this->em()->clear();
        self::assertNull($this->em()->find(NodesSources::class, $translated->getId()));

        $this->client->request('GET', '/rz-admin/nodes/source/delete/'.$source->getId());
        self::assertResponseStatusCodeSame(400, 'The last node-source cannot be removed.');
    }

    private function unusedLocale(): string
    {
        $used = array_map(fn (Translation $translation) => $translation->getLocale(), $this->em()->getRepository(Translation::class)->findAll());
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);

        return $locale;
    }

    private function createDocument(): Document
    {
        $document = (new Document())->setFilename('form-'.uniqid().'.jpg')->setMimeType('image/jpeg')->setFolder('form');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    /**
     * To create before the node-source referencing it: it is removed after it.
     */
    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('ns-form-ref-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function editUrl(NodesSources $source): string
    {
        return sprintf('/rz-admin/nodes/edit/%s/source/%s', $source->getNode()->getId(), $source->getTranslation()->getId());
    }

    private function createSource(string $nodeTypeName): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(DecoratedNodeTypes::class)->get($nodeTypeName);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles, ?Node $chroot = null): void
    {
        $user = new User();
        $user->setUsername('ns-form-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        if (null !== $chroot) {
            $user->setChroot($chroot);
        }
        $this->em()->persist($user);
        $this->em()->flush();
        // Removed before the nodes it may be chrooted on.
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function reload(NodesSources $source): NodesSources
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(NodesSources::class, $source->getId());
        self::assertInstanceOf(NodesSources::class, $reloaded);

        return $reloaded;
    }
}
