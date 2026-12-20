<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Attribute\AttributeGroupInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeGroupTranslationInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Attribute\AttributeTranslationInput;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\SolrBundle\Message\SolrReindexMessage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * AttributeManager votes AttributeVoter for an explicit actor, checks without any effect, keeps codes, translations
 * and translated group names unique, only attaches attachable documents, and saves the back-office forms.
 */
final class AttributeManagerTest extends WebTestCase
{
    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_ATTRIBUTES'];
    private const array DELETE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_ATTRIBUTES', 'ROLE_ACCESS_ATTRIBUTES_DELETE'];
    private const array DOCUMENT_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_ATTRIBUTES', 'ROLE_ACCESS_DOCUMENTS'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'am-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        // Attributes and groups created by the manager or the back-office are found by their code or canonical name.
        foreach ([Attribute::class => 'code', AttributeGroup::class => 'canonicalName'] as $class => $field) {
            foreach ($em->getRepository($class)->findAll() as $entity) {
                if (str_starts_with((string) $entity->{'get'.ucfirst($field)}(), $this->prefix)) {
                    $this->created[] = [$class, (int) $entity->getId()];
                }
            }
        }
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testReadOnlyAndUngrantedActorsAreRefused(): void
    {
        try {
            $this->manager()->checkCreate($this->actor(['ROLE_BACKEND_USER']), new AttributeInput($this->prefix));
            self::fail('Creating an attribute requires ROLE_ACCESS_ATTRIBUTES.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->manager()->create($this->actor(self::ROLES, readOnly: true), new AttributeInput($this->prefix));
            self::fail('A read-only actor only checks.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        self::assertTrue($this->manager()->checkCreate($this->actor(self::ROLES, readOnly: true), new AttributeInput($this->prefix))->isValid());

        $attribute = $this->manager()->create($this->actor(self::ROLES), new AttributeInput($this->prefix.'-delete'));
        try {
            $this->manager()->checkDelete($this->actor(self::ROLES), $attribute);
            self::fail('Deleting an attribute requires ROLE_ACCESS_ATTRIBUTES_DELETE.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->manager()->createGroup($this->actor(['ROLE_BACKEND_USER']), new AttributeGroupInput($this->prefix));
            self::fail('Creating a group requires ROLE_ACCESS_ATTRIBUTES.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(0, $this->countAttributes($this->prefix));
    }

    public function testCheckHasNoEffectAndCodesAreUnique(): void
    {
        $actor = $this->actor(self::ROLES);
        $attribute = $this->manager()->create($actor, new AttributeInput($this->prefix.' Ma Couleur', weight: 3));
        $code = $attribute->getCode();
        self::assertSame($this->prefix.'-ma-couleur', $code);

        // The stored code is compared, slugified, whatever the case.
        self::assertSame(['code'], $this->paths($this->manager()->checkCreate($actor, new AttributeInput($this->prefix.'-ma-couleur'))->violations));
        self::assertSame(['code'], $this->paths($this->manager()->checkCreate($actor, new AttributeInput(''))->violations));
        self::assertSame(['type'], $this->paths($this->manager()->checkCreate($actor, new AttributeInput($this->prefix.'-type', type: 99))->violations));
        // Its own code is not a duplicate.
        $check = $this->manager()->checkUpdate($actor, $attribute, new AttributeInput(strtoupper($code), weight: 9));
        self::assertTrue($check->isValid());
        self::assertSame(['from' => 3, 'to' => 9], $check->changes['attributes/'.$attribute->getId().'/weight']);
        self::assertSame(3, $this->reload($attribute)->getWeight(), 'check has no effect');

        $attribute = $this->reload($attribute);
        $this->manager()->update($actor, $attribute, new AttributeInput($code, weight: 9));
        self::assertSame(9, $this->reload($attribute)->getWeight());
    }

    public function testColorIsCheckedWhenItChangesOnly(): void
    {
        $actor = $this->actor(self::ROLES);
        self::assertSame(['color'], $this->paths($this->manager()->checkCreate($actor, new AttributeInput($this->prefix.'-new', color: 'red'))->violations));
        self::assertTrue($this->manager()->checkCreate($actor, new AttributeInput($this->prefix.'-new', color: null))->isValid());

        // A color stored before the check (e.g. imported) never blocks other edits.
        $attribute = $this->manager()->create($actor, new AttributeInput($this->prefix.'-legacy'));
        $attribute->setColor('red');
        $this->em()->flush();
        $input = AttributeInput::fromAttribute($attribute);
        $input->weight = 7;
        $this->manager()->update($actor, $attribute, $input);
        self::assertSame(7, $this->reload($attribute)->getWeight());
        self::assertTrue($this->manager()->checkImport($actor, (string) json_encode([['code' => $attribute->getCode(), 'weight' => 8]]))->isValid());

        $attribute = $this->reload($attribute);
        $input = AttributeInput::fromAttribute($attribute);
        $input->color = 'blue';
        self::assertSame(['color'], $this->paths($this->manager()->checkUpdate($actor, $attribute, $input)->violations));
        self::assertSame(['[0][color]'], $this->paths($this->manager()->checkImport($actor, (string) json_encode([['code' => $attribute->getCode(), 'color' => 'blue']]))->violations));
    }

    public function testTranslationsAreUniqueAndUpdatedInPlace(): void
    {
        $actor = $this->actor(self::ROLES);
        [$default, $french] = [$this->translation(null), $this->translation('fr')];
        $attribute = $this->manager()->create($actor, new AttributeInput($this->prefix, type: AttributeInterface::ENUM_T, translations: [
            new AttributeTranslationInput($default, 'Colour', ['red', 'blue']),
        ]));

        $check = $this->manager()->checkUpdate($actor, $attribute, new AttributeInput($this->prefix, type: AttributeInterface::ENUM_T, translations: [
            new AttributeTranslationInput($french, 'Couleur'),
            new AttributeTranslationInput($french, 'Teinte'),
        ]));
        self::assertSame(['translations[1].translation'], $this->paths($check->violations));
        self::assertSame(['translations[0].label'], $this->paths($this->manager()->checkUpdate($actor, $attribute, new AttributeInput($this->prefix, translations: [
            new AttributeTranslationInput($default, str_repeat('a', 251)),
        ]))->violations));

        $attribute = $this->reload($attribute);
        [$default, $french] = [$this->translation(null), $this->translation('fr')];
        $translationId = $attribute->getAttributeTranslations()->first()?->getId();
        $this->manager()->update($actor, $attribute, new AttributeInput($this->prefix, type: AttributeInterface::ENUM_T, translations: [
            new AttributeTranslationInput($default, 'Color', ['red', 'green']),
            new AttributeTranslationInput($french, 'Couleur', ['rouge']),
        ]));
        $attribute = $this->reload($attribute);
        self::assertSame('Color', $attribute->getLabelOrCode($this->translation(null)));
        self::assertSame(['red', 'green'], $attribute->getOptions($this->translation(null)));
        self::assertSame(['rouge'], $attribute->getOptions($this->translation('fr')));
        self::assertContains($translationId, $attribute->getAttributeTranslations()->map(fn ($t) => $t->getId())->toArray(), 'updated in place');

        $this->manager()->update($actor, $attribute, new AttributeInput($this->prefix, type: AttributeInterface::ENUM_T, translations: [
            new AttributeTranslationInput($this->translation('fr'), 'Couleur', ['rouge']),
        ]));
        $translations = $this->reload($attribute)->getAttributeTranslations();
        self::assertCount(1, $translations);
        self::assertSame('fr', $translations->first()?->getTranslation()?->getLocale());
    }

    public function testAddedDocumentsMustBeAttachableAndKeepTheirOrder(): void
    {
        $kept = $this->createDocument('kept');
        $added = $this->createDocument('added');
        $attribute = $this->manager()->create($this->actor(self::DOCUMENT_ROLES), new AttributeInput($this->prefix, documents: [$kept]));

        $attribute = $this->reload($attribute);
        [$kept, $added] = [$this->em()->find(Document::class, $kept->getId()), $this->em()->find(Document::class, $added->getId())];
        self::assertInstanceOf(Document::class, $kept);
        self::assertInstanceOf(Document::class, $added);
        $attributesOnly = $this->actor(self::ROLES);
        // A document already linked is kept without any vote, but a new one must be attachable.
        self::assertTrue($this->manager()->checkUpdate($attributesOnly, $attribute, new AttributeInput($this->prefix, documents: [$kept]))->isValid());
        try {
            $this->manager()->checkUpdate($attributesOnly, $attribute, new AttributeInput($this->prefix, documents: [$added, $kept]));
            self::fail('A document that cannot be attached must be refused.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $check = $this->manager()->checkUpdate($this->actor(self::DOCUMENT_ROLES), $attribute, new AttributeInput($this->prefix, documents: [$added, $kept]));
        self::assertSame(['from' => [$kept->getId()], 'to' => [$added->getId(), $kept->getId()]], $check->changes['attributes/'.$attribute->getId().'/documents']);
        $this->manager()->update($this->actor(self::DOCUMENT_ROLES), $attribute, new AttributeInput($this->prefix, documents: [$added, $kept]));
        self::assertSame([$added->getId(), $kept->getId()], $this->documentIds($this->reload($attribute)));

        $this->manager()->update($attributesOnly, $this->reload($attribute), new AttributeInput($this->prefix));
        self::assertSame([], $this->documentIds($this->reload($attribute)));
    }

    public function testDeletionWarnsAboutNodeValuesAndDeletesThem(): void
    {
        $attribute = $this->manager()->create($this->actor(self::ROLES), new AttributeInput($this->prefix));
        $node = $this->createNode();
        $value = (new AttributeValue())->setAttribute($attribute);
        $value->setAttributable($node);
        $this->em()->persist($value);
        $this->em()->flush();
        $valueId = $value->getId();

        $attribute = $this->reload($attribute);
        $actor = $this->actor(self::DELETE_ROLES);
        $check = $this->manager()->checkUpdate($actor, $attribute, new AttributeInput($this->prefix, type: AttributeInterface::INTEGER_T));
        self::assertCount(1, $check->warnings, 'changing the type of an attribute holding values');
        $check = $this->manager()->checkDelete($actor, $attribute);
        self::assertSame(['from' => $attribute->getCode(), 'to' => null], $check->changes['attributes/'.$attribute->getId().'/code']);
        self::assertCount(1, $check->warnings);
        self::assertStringContainsString('1', $check->warnings[0]);

        // Values are indexed in Solr under the attribute code: renaming or deleting it reindexes the node.
        $this->transport()->reset();
        $attribute = $this->manager()->update($actor, $attribute, new AttributeInput($this->prefix.'-renamed'));
        self::assertSame([$node->getId()], $this->reindexedNodeIds());
        $this->transport()->reset();

        $id = $attribute->getId();
        $this->manager()->delete($actor, $attribute);
        $this->em()->clear();
        self::assertNull($this->em()->find(Attribute::class, $id));
        self::assertNull($this->em()->find(AttributeValue::class, $valueId));
        self::assertSame([$node->getId()], $this->reindexedNodeIds());
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /**
     * @return list<mixed> the node ids of the Solr reindexing messages sent
     */
    private function reindexedNodeIds(): array
    {
        return array_values(array_map(
            fn (SolrReindexMessage $message) => $message->getIdentifier(),
            array_filter(
                array_map(fn (Envelope $envelope) => $envelope->getMessage(), $this->transport()->getSent()),
                fn (object $message) => $message instanceof SolrReindexMessage && Node::class === $message->getClassname(),
            ),
        ));
    }

    public function testGroupsHaveUniqueTranslatedNamesAndKeepTheirAttributesOnDeletion(): void
    {
        $actor = $this->actor(self::ROLES);
        $default = $this->translation(null);
        $group = $this->manager()->createGroup($actor, new AttributeGroupInput($this->prefix.'-sizes', [
            new AttributeGroupTranslationInput($default, 'Tailles '.$this->prefix),
        ]));
        self::assertSame('Tailles '.$this->prefix, $group->getName());

        // A translated name is compared as the database collation does, case ignored.
        self::assertSame(['translations[0].name'], $this->paths($this->manager()->checkCreateGroup($actor, new AttributeGroupInput($this->prefix.'-other', [
            new AttributeGroupTranslationInput($default, 'TAILLES '.$this->prefix),
        ]))->violations));
        self::assertSame(['canonicalName'], $this->paths($this->manager()->checkCreateGroup($actor, new AttributeGroupInput(strtoupper($this->prefix.'-sizes')))->violations));
        // Its own names are not duplicates.
        self::assertTrue($this->manager()->checkUpdateGroup($actor, $group, new AttributeGroupInput($this->prefix.'-sizes', [
            new AttributeGroupTranslationInput($default, 'tailles '.$this->prefix),
        ]))->isValid());

        $group = $this->reload($group);
        $attribute = $this->manager()->create($actor, new AttributeInput($this->prefix, $group));
        $group = $this->reload($group);
        $check = $this->manager()->checkDeleteGroup($actor, $group);
        self::assertCount(1, $check->warnings);

        $groupId = $group->getId();
        $this->manager()->deleteGroup($actor, $group);
        $this->em()->clear();
        self::assertNull($this->em()->find(AttributeGroup::class, $groupId));
        self::assertNull($this->reload($attribute)->getGroup(), 'the attribute is kept, without group');
    }

    public function testBackofficeFormsSaveThroughManagerAndKeepDocumentsOfInvalidForms(): void
    {
        $document = $this->createDocument('form');
        $taken = $this->manager()->create($this->actor(self::ROLES), new AttributeInput($this->prefix.'-taken'));
        $attribute = $this->manager()->create($this->actor(self::DOCUMENT_ROLES), new AttributeInput($this->prefix.'-form', documents: [$document]));
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');

        // A code already used is shown on its field, and the documents of the invalid form are kept.
        $url = '/rz-admin/attributes/edit/'.$attribute->getId();
        $this->submitAttributeForm($url, ['code' => $taken->getCode(), 'attributeDocuments' => [$document->getId()]]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#edit-attribute-form', 'This value is already used.');
        $attribute = $this->reload($attribute);
        self::assertSame($this->prefix.'-form', $attribute->getCode());
        self::assertSame([$document->getId()], $this->documentIds($attribute));

        $this->submitAttributeForm($url, ['weight' => '12', 'attributeDocuments' => [$document->getId()]]);
        self::assertResponseRedirects();
        $attribute = $this->reload($attribute);
        self::assertSame(12, $attribute->getWeight());
        self::assertSame([$document->getId()], $this->documentIds($attribute));

        $crawler = $this->client->request('GET', '/rz-admin/attributes/groups/add');
        $this->client->submit($crawler->filter('#add-attribute-group-form')->form(['attribute_group[canonicalName]' => $this->prefix.'-group']));
        self::assertResponseRedirects();
        self::assertSame(1, $this->countGroups($this->prefix.'-group'));
    }

    /**
     * Submits the attribute edit form with the given values; documents are sent as the back-office drawer does.
     *
     * @param array<string, mixed> $values
     */
    private function submitAttributeForm(string $url, array $values): void
    {
        $form = $this->client->request('GET', $url)->filter('#edit-attribute-form')->form();
        $phpValues = $form->getPhpValues();
        $phpValues['attribute'] = [...$phpValues['attribute'], ...$values];
        $this->client->request('POST', $url, $phpValues);
    }

    /**
     * @return list<string>
     */
    private function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    /**
     * @return list<int|string|null>
     */
    private function documentIds(Attribute $attribute): array
    {
        return array_values(array_map(fn (Document $document) => $document->getId(), $attribute->getDocuments()->toArray()));
    }

    /**
     * @template T of Attribute|AttributeGroup
     *
     * @param T $entity
     *
     * @return T
     */
    private function reload(Attribute|AttributeGroup $entity): Attribute|AttributeGroup
    {
        $this->em()->clear();
        $reloaded = $this->em()->find($entity::class, $entity->getId());
        self::assertInstanceOf($entity::class, $reloaded);

        return $reloaded;
    }

    private function countAttributes(string $code): int
    {
        return $this->em()->getRepository(Attribute::class)->count(['code' => $code]);
    }

    private function countGroups(string $canonicalName): int
    {
        return $this->em()->getRepository(AttributeGroup::class)->count(['canonicalName' => $canonicalName]);
    }

    private function translation(?string $locale): Translation
    {
        $repository = static::getContainer()->get(TranslationRepository::class);
        $translation = null === $locale ? $repository->findDefault() : $repository->findOneByLocale($locale);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function createDocument(string $suffix): Document
    {
        $document = new Document();
        $document->setFolder(DocumentFolderGenerator::generateFolderName());
        $document->setFilename($this->prefix.'-'.$suffix.'.txt');
        $document->setMimeType('text/plain');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createNode(): Node
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $source = static::getContainer()->get(NodeCreator::class)
            ->create(Actor::system(), new NodeCreationInput($nodeType, $this->translation(null), null, $this->prefix));
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source->getNode();
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-actor-'.uniqid());
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function manager(): AttributeManager
    {
        return static::getContainer()->get(AttributeManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
