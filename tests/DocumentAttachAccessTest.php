<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\Core\AbstractEntities\AbstractField;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A document newly attached to a node-source, a tag or an attribute must be readable by the user from the
 * back-office: private documents need the documents role, custom form answer attachments also need the custom
 * forms role. Documents already attached are kept as is, and public documents stay attachable.
 */
final class DocumentAttachAccessTest extends WebTestCase
{
    private const NODES_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_DOCUMENTS'];
    private const TAGS_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS', 'ROLE_ACCESS_DOCUMENTS'];
    private const ATTRIBUTES_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_ATTRIBUTES', 'ROLE_ACCESS_DOCUMENTS'];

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
        try {
            static::getContainer()->get('doctrine')->resetManager();
            $em = $this->em();
            foreach (array_reverse($this->created) as [$class, $id]) {
                // A removed document still referenced by a loaded entity would be persisted again by cascade.
                $em->clear();
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testNodeSourceRefusesNewAttachmentWithoutCustomFormsRole(): void
    {
        $source = $this->createSource();
        $attachment = $this->createAttachment();
        $this->login(self::NODES_ROLES);

        $this->submitNodeSourceDocuments($source, [$attachment->getId()]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->nodeSourceDocumentIds($source));
    }

    public function testNodeSourceAcceptsNewAttachmentWithCustomFormsRole(): void
    {
        $source = $this->createSource();
        $attachment = $this->createAttachment();
        $this->login([...self::NODES_ROLES, 'ROLE_ACCESS_CUSTOMFORMS']);

        $this->submitNodeSourceDocuments($source, [$attachment->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSame([$attachment->getId()], $this->nodeSourceDocumentIds($source));
    }

    public function testNodeSourceKeepsExistingAttachmentWithoutCustomFormsRole(): void
    {
        $source = $this->createSource();
        $attachment = $this->createAttachment();
        $document = $this->createDocument(private: false);
        $managedSource = $this->em()->find(NodesSources::class, $source->getId());
        self::assertInstanceOf(NodesSources::class, $managedSource);
        $managedSource->addDocumentsByFields(new NodesSourcesDocuments(
            $managedSource,
            $this->em()->find(Document::class, $attachment->getId()) ?? $attachment,
            $managedSource->getNode()->getNodeType()->getFieldByName('image')
        ));
        $this->em()->flush();
        $this->login(self::NODES_ROLES);

        $this->submitNodeSourceDocuments($source, [$attachment->getId(), $document->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSame([$attachment->getId(), $document->getId()], $this->nodeSourceDocumentIds($source));
    }

    public function testNodeSourceAcceptsPrivateDocumentWithDocumentsRole(): void
    {
        $source = $this->createSource();
        $document = $this->createDocument(private: true);
        $this->login(self::NODES_ROLES);

        $this->submitNodeSourceDocuments($source, [$document->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSame([$document->getId()], $this->nodeSourceDocumentIds($source));
    }

    public function testAttributeRefusesNewPrivateDocumentWithoutDocumentsRole(): void
    {
        $attribute = $this->createAttribute();
        $private = $this->createDocument(private: true);
        $public = $this->createDocument(private: false);
        $this->login(['ROLE_BACKEND_USER', 'ROLE_ACCESS_ATTRIBUTES']);

        $uri = sprintf('/rz-admin/attributes/edit/%d', $attribute->getId());
        $this->submitDocuments($uri, 'form#edit-attribute-form', 'attributeDocuments', [$private->getId()]);
        self::assertResponseStatusCodeSame(403);

        $this->submitDocuments($uri, 'form#edit-attribute-form', 'attributeDocuments', [$public->getId()]);
        self::assertResponseRedirects();
        self::assertSame(1, $this->em()->getRepository(AttributeDocuments::class)->count(['attribute' => $attribute->getId()]));
    }

    public function testTagRefusesNewAttachmentWithoutCustomFormsRole(): void
    {
        $tagTranslation = $this->createTagTranslation();
        $attachment = $this->createAttachment();
        $this->login(self::TAGS_ROLES);

        $uri = sprintf('/rz-admin/tags/edit/%d/translation/%d', $tagTranslation->getTag()->getId(), $tagTranslation->getTranslation()->getId());
        $this->submitDocuments($uri, 'form#edit-tag-form', 'tagTranslationDocuments', [$attachment->getId()]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em()->getRepository(TagTranslationDocuments::class)->count(['tagTranslation' => $tagTranslation->getId()]));
    }

    public function testTagAcceptsNewAttachmentWithCustomFormsRole(): void
    {
        $tagTranslation = $this->createTagTranslation();
        $attachment = $this->createAttachment();
        $this->login([...self::TAGS_ROLES, 'ROLE_ACCESS_CUSTOMFORMS']);

        $uri = sprintf('/rz-admin/tags/edit/%d/translation/%d', $tagTranslation->getTag()->getId(), $tagTranslation->getTranslation()->getId());
        $this->submitDocuments($uri, 'form#edit-tag-form', 'tagTranslationDocuments', [$attachment->getId()]);

        self::assertResponseRedirects();
        self::assertSame(1, $this->em()->getRepository(TagTranslationDocuments::class)->count(['tagTranslation' => $tagTranslation->getId()]));
    }

    public function testAttributeRefusesNewAttachmentWithoutCustomFormsRole(): void
    {
        $attribute = $this->createAttribute();
        $attachment = $this->createAttachment();
        $this->login(self::ATTRIBUTES_ROLES);

        $uri = sprintf('/rz-admin/attributes/edit/%d', $attribute->getId());
        $this->submitDocuments($uri, 'form#edit-attribute-form', 'attributeDocuments', [$attachment->getId()]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em()->getRepository(AttributeDocuments::class)->count(['attribute' => $attribute->getId()]));
    }

    public function testAttributeKeepsExistingAttachmentWithoutCustomFormsRole(): void
    {
        $attribute = $this->createAttribute();
        $attachment = $this->createAttachment();
        $managedAttribute = $this->em()->find(Attribute::class, $attribute->getId());
        self::assertInstanceOf(Attribute::class, $managedAttribute);
        $this->em()->persist(new AttributeDocuments(
            $managedAttribute,
            $this->em()->find(Document::class, $attachment->getId()) ?? $attachment
        ));
        $this->em()->flush();
        $this->em()->clear();
        $this->login(self::ATTRIBUTES_ROLES);

        $uri = sprintf('/rz-admin/attributes/edit/%d', $attribute->getId());
        $this->submitDocuments($uri, 'form#edit-attribute-form', 'attributeDocuments', [$attachment->getId()]);

        self::assertResponseRedirects();
        self::assertSame(1, $this->em()->getRepository(AttributeDocuments::class)->count(['attribute' => $attribute->getId()]));
    }

    /**
     * Submits the node-source edit form with the given documents in its document field, as the back-office does.
     *
     * @param list<int|null> $documentIds
     */
    private function submitNodeSourceDocuments(NodesSources $source, array $documentIds): void
    {
        $uri = sprintf('/rz-admin/nodes/edit/%d/source/%d', $source->getNode()->getId(), $source->getTranslation()->getId());
        $form = $this->client->request('GET', $uri)->filter('form#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        $values[$form->getName()]['image'] = $documentIds;
        $this->client->request('POST', $uri, $values, [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    /**
     * @param list<int|null> $documentIds
     */
    private function submitDocuments(string $uri, string $selector, string $field, array $documentIds): void
    {
        $crawler = $this->client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter($selector)->form();
        $values = $form->getPhpValues();
        $values[$form->getName()][$field] = $documentIds;
        $this->client->request('POST', $uri, $values);
    }

    /**
     * @return list<int>
     */
    private function nodeSourceDocumentIds(NodesSources $source): array
    {
        $this->em()->clear();
        $documents = $this->em()->getRepository(NodesSourcesDocuments::class)->findBy(
            ['nodeSource' => $source->getId(), 'fieldName' => 'image'],
            ['position' => 'ASC'],
        );

        return array_map(fn (NodesSourcesDocuments $nsd) => (int) $nsd->getDocument()->getId(), $documents);
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername('document-attach-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $roleRepository = $this->em()->getRepository(Role::class);
        foreach ($roles as $roleName) {
            if (0 === $roleRepository->countByName($roleName)) {
                // Role created on demand: remove it afterwards.
                $this->created[] = [Role::class, (int) $roleRepository->findOneByName($roleName)->getId()];
            }
            $user->addRoleEntity($roleRepository->findOneByName($roleName));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];
        $this->client->loginUser($user, 'main');
    }

    /**
     * MenuLink has no required field and an "image" document field: its edit form is valid and saved.
     */
    private function createSource(): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('MenuLink');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function createTagTranslation(): TagTranslation
    {
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);
        $tag = new Tag();
        $tag->setTagName('document-attach-' . uniqid());
        $this->em()->persist($tag);
        $tagTranslation = new TagTranslation($tag, $translation);
        $tagTranslation->setName($tag->getTagName());
        $this->em()->persist($tagTranslation);
        $this->em()->flush();
        $this->created[] = [Tag::class, (int) $tag->getId()];

        return $tagTranslation;
    }

    private function createAttribute(): Attribute
    {
        $attribute = new Attribute();
        $attribute->setCode('document_attach_' . uniqid());
        $this->em()->persist($attribute);
        $this->em()->flush();
        $this->created[] = [Attribute::class, (int) $attribute->getId()];

        return $attribute;
    }

    private function createDocument(bool $private): Document
    {
        $document = new Document();
        $document->setPrivate($private);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    /**
     * A private document attached to a custom form answer.
     */
    private function createAttachment(): Document
    {
        $document = $this->createDocument(private: true);

        $customForm = new CustomForm();
        $customForm->setName('document-attach-' . uniqid());
        $this->em()->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(AbstractField::DOCUMENTS_T);
        $customForm->addField($field);
        $this->em()->persist($field);

        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $this->em()->persist($answer);
        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($document);
        $this->em()->persist($attribute);
        $this->em()->flush();
        // Custom form removal cascades to its answers and their attributes, then removes the document.
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];
        $this->em()->clear();

        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $reloaded);
        self::assertTrue($reloaded->isCustomFormAttachment());

        return $reloaded;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
