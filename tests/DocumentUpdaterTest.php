<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\DocumentTranslationInput;
use RZ\Roadiz\CoreBundle\Document\DocumentTranslationVersionReverter;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdateInput;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdater;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Document\DocumentTranslationUpdatedEvent;
use RZ\Roadiz\CoreBundle\Repository\DocumentTranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Events\DocumentUpdatedEvent;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * DocumentUpdater votes each changed group of fields for an explicit actor, checks without any effect, validates the
 * file name and dates, saves in one transaction and creates document translations on save only; versions of a
 * document translation are previewed without touching it and restored through the updater.
 */
final class DocumentUpdaterTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array DOCUMENTS = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'];
    private const array LIMITATIONS = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS_LIMITATIONS'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        // Hyphen-free: stored file names are sanitized.
        $this->prefix = 'dup'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if ($entity instanceof Document && null !== $entity->getMountPath() && $this->storage()->fileExists($entity->getMountPath())) {
                $this->storage()->delete($entity->getMountPath());
            }
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCheckHasNoEffectAndReadOnlyActorIsRefused(): void
    {
        $document = $this->createDocument();
        $input = DocumentUpdateInput::fromDocument($document);
        $input->filename = $this->prefix.'renamed.txt';
        $input->imageAverageColor = '#ff0000';
        $updated = self::collectEvents(DocumentUpdatedEvent::class);

        $result = $this->updater()->check($this->actor(self::DOCUMENTS, readOnly: true), $document, $input);

        self::assertTrue($result->isValid());
        self::assertSame(['from' => null, 'to' => '#ff0000'], $result->changes[sprintf('documents/%d/imageAverageColor', $document->getId())]);
        self::assertSame(['The document file URL changes.'], $result->warnings);
        self::assertSame($this->prefix.'.txt', $document->getFilename());
        self::assertNull($document->getImageAverageColor());
        self::assertCount(0, $updated);

        $this->expectException(ReadOnlyActorException::class);
        $this->updater()->update($this->actor(self::DOCUMENTS, readOnly: true), $document, $input);
    }

    public function testEachChangedGroupIsVoted(): void
    {
        $document = $this->createDocument();
        $limitations = $this->actor(self::LIMITATIONS);

        // Copyright dates only need EDIT_LIMITATIONS.
        $input = DocumentUpdateInput::fromDocument($document);
        $input->copyrightValidUntil = new \DateTime('2030-01-01 00:00:00');
        $this->updater()->update($limitations, $document, $input);
        self::assertEquals(new \DateTime('2030-01-01 00:00:00'), $this->reload($document)->getCopyrightValidUntil());

        $document = $this->reload($document);
        foreach ([
            'other field without EDIT' => [$limitations, fn (DocumentUpdateInput $input) => $input->mediaDuration = 12],
            'copyright without EDIT_LIMITATIONS' => [$this->actor(self::DOCUMENTS), fn (DocumentUpdateInput $input) => $input->copyrightValidSince = new \DateTime('2020-01-01')],
            'privacy without TOGGLE_PRIVATE' => [$this->actor(self::DOCUMENTS), fn (DocumentUpdateInput $input) => $input->private = true],
            'creation date without EDIT_CREATION_DATE' => [$this->actor(self::DOCUMENTS), fn (DocumentUpdateInput $input) => $input->createdAt = new \DateTime('2000-01-01')],
            'nothing without any edition role' => [$this->actor(['ROLE_BACKEND_USER']), fn (DocumentUpdateInput $input) => null],
        ] as $case => [$actor, $change]) {
            $input = DocumentUpdateInput::fromDocument($document);
            $change($input);
            try {
                $this->updater()->check($actor, $document, $input);
                self::fail(sprintf('Expected a refusal: %s.', $case));
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }

        $input = DocumentUpdateInput::fromDocument($document);
        $input->createdAt = new \DateTime('2000-01-01 00:00:00');
        $this->updater()->update($this->actor([...self::DOCUMENTS, 'ROLE_ACCESS_DOCUMENTS_CREATION_DATE']), $document, $input);
        self::assertEquals(new \DateTime('2000-01-01 00:00:00'), $this->reload($document)->getCreatedAt());
    }

    public function testAddedThumbnailMustBeAttachable(): void
    {
        $document = $this->createDocument();
        $attachmentId = $this->attachToAnswer($this->createDocument('answer', private: true))->getId();
        $document = $this->reload($document);
        $attachment = $this->em()->find(Document::class, $attachmentId);
        self::assertInstanceOf(Document::class, $attachment);
        $input = DocumentUpdateInput::fromDocument($document);
        $input->thumbnails = [$attachment];

        try {
            $this->updater()->check($this->actor(self::DOCUMENTS), $document, $input);
            self::fail('A custom form answer attachment must not become a thumbnail without reading the answer.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $thumbnail = $this->createDocument('thumbnail');
        $input->thumbnails = [$thumbnail];
        $this->updater()->update($this->actor(self::DOCUMENTS), $document, $input);
        self::assertSame($document->getId(), $this->reload($thumbnail)->getOriginal()?->getId());
    }

    /**
     * Private thumbnails (derivatives of a private document) are hidden from getThumbnails(), hence from the input:
     * changing the public thumbnails must keep them attached.
     */
    public function testChangingThumbnailsKeepsPrivateThumbnails(): void
    {
        $document = $this->createDocument(private: true);
        $private = $this->createDocument('private', private: true);
        $private->setOriginal($document);
        $this->em()->flush();
        $public = $this->createDocument('public');
        $document = $this->reload($document);
        $input = DocumentUpdateInput::fromDocument($document);
        self::assertSame([], $input->thumbnails);
        $public = $this->em()->find(Document::class, $public->getId());
        self::assertInstanceOf(Document::class, $public);
        $input->thumbnails = [$public];

        $this->updater()->update($this->actor(self::DOCUMENTS), $document, $input);

        self::assertSame($document->getId(), $this->reload($private)->getOriginal()?->getId());
        self::assertSame($document->getId(), $this->reload($public)->getOriginal()?->getId());

        $document = $this->reload($document);
        $input = DocumentUpdateInput::fromDocument($document);
        $input->thumbnails = [];
        $this->updater()->update($this->actor(self::DOCUMENTS), $document, $input);

        self::assertSame($document->getId(), $this->reload($private)->getOriginal()?->getId());
        self::assertNull($this->reload($public)->getOriginal());
    }

    public function testInvalidValuesAreViolations(): void
    {
        $document = $this->createDocument();
        $this->storage()->write($document->getMountFolderPath().'/'.$this->prefix.'taken.txt', 'taken');
        $actor = $this->actor([...self::DOCUMENTS, 'ROLE_ACCESS_DOCUMENTS_CREATION_DATE']);

        foreach ([
            'filename.extensionCannotChange' => fn (DocumentUpdateInput $input) => $input->filename = $this->prefix.'.html',
            'filename.alreadyExists' => fn (DocumentUpdateInput $input) => $input->filename = $this->prefix.'taken.txt',
            'createdAt' => fn (DocumentUpdateInput $input) => $input->createdAt = new \DateTime('+1 year'),
            'imageCropAlignment' => fn (DocumentUpdateInput $input) => $input->imageCropAlignment = 'middle',
            'thumbnails' => fn (DocumentUpdateInput $input) => $input->thumbnails = [$document],
            'color.should.be.formatted.in.hexadecimal' => fn (DocumentUpdateInput $input) => $input->imageAverageColor = 'red',
            'document.embedPlatform.unknown' => fn (DocumentUpdateInput $input) => $input->embedPlatform = 'unknown-platform',
        ] as $expected => $change) {
            $input = DocumentUpdateInput::fromDocument($document);
            $change($input);
            $found = [];
            foreach ($this->updater()->check($actor, $document, $input)->violations as $violation) {
                $found = [...$found, $violation->getMessageTemplate(), $violation->getPropertyPath()];
            }
            self::assertContains($expected, $found);
        }

        // A known platform and an hexadecimal color, whatever its case.
        $input = DocumentUpdateInput::fromDocument($document);
        $input->embedPlatform = 'youtube';
        $input->imageAverageColor = '#A1b2C3';
        self::assertTrue($this->updater()->check($actor, $document, $input)->isValid());

        $input = DocumentUpdateInput::fromDocument($document);
        $input->filename = $this->prefix.'.html';
        $this->expectException(ValidationFailedException::class);
        $this->updater()->update($actor, $document, $input);
    }

    public function testUpdateRenamesSetsFoldersAndDispatchesInsideTransaction(): void
    {
        $document = $this->createDocument();
        $oldPath = (string) $document->getMountPath();
        $folder = new Folder();
        $folder->setFolderName($this->prefix.'-folder');
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];
        $connection = $this->em()->getConnection();
        $seen = [];
        foreach ([DocumentInFolderEvent::class, DocumentUpdatedEvent::class] as $event) {
            static::getContainer()->get('event_dispatcher')->addListener($event, function () use ($connection, &$seen, $event): void {
                $seen[] = [$event, $connection->isTransactionActive()];
            });
        }

        $input = DocumentUpdateInput::fromDocument($document);
        $input->filename = $this->prefix.' Renamed.txt';
        $input->folders = [$folder];
        $this->updater()->update(Actor::system(), $document, $input);

        self::assertSame([[DocumentInFolderEvent::class, true], [DocumentUpdatedEvent::class, true]], $seen);
        $reloaded = $this->reload($document);
        self::assertSame(StringHandler::cleanForFilename($this->prefix.' Renamed.txt'), $reloaded->getFilename());
        self::assertSame([$folder->getId()], array_map(fn ($folder) => $folder->getId(), $reloaded->getFolders()->toArray()));
        self::assertTrue($this->storage()->fileExists((string) $reloaded->getMountPath()));
        self::assertFalse($this->storage()->fileExists($oldPath));
    }

    public function testTranslationIsCreatedOnSaveOnlyAndDispatchedInsideTransaction(): void
    {
        $document = $this->createDocument();
        $translation = $this->defaultTranslation();
        $this->login(self::DOCUMENTS);

        $this->client->request('GET', sprintf('/rz-admin/documents/meta/%d/%d', $document->getId(), $translation->getId()));
        self::assertResponseIsSuccessful();
        self::assertNull($this->translations()->findOneByDocumentAndTranslation($this->reload($document), $translation));

        $document = $this->reload($document);
        $translation = $this->defaultTranslation();
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(DocumentTranslationUpdatedEvent::class, function () use ($connection, &$seen): void {
            $seen[] = $connection->isTransactionActive();
        });
        $result = $this->updater()->checkTranslation(Actor::system(), $document, $translation, new DocumentTranslationInput('Caption'));
        self::assertSame(['from' => null, 'to' => 'Caption'], $result->changes[sprintf('documents/%d/translations/%s/name', $document->getId(), $translation->getLocale())]);
        self::assertNull($this->translations()->findOneByDocumentAndTranslation($document, $translation));

        $this->updater()->updateTranslation(Actor::system(), $document, $translation, new DocumentTranslationInput('Caption'));

        self::assertSame([true], $seen);
        self::assertSame('Caption', $this->translations()->findOneByDocumentAndTranslation($document, $translation)?->getName());
        // Saved again unchanged: nothing is written nor dispatched.
        $this->updater()->updateTranslation(Actor::system(), $document, $translation, new DocumentTranslationInput('Caption'));
        self::assertSame([true], $seen);
        try {
            $this->updater()->checkTranslation($this->actor(['ROLE_BACKEND_USER']), $document, $translation, new DocumentTranslationInput('Other'));
            self::fail('Translating must be denied.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testBackofficeSavesTranslationAndRevertsVersion(): void
    {
        $document = $this->createDocument();
        $translation = $this->defaultTranslation();
        $this->login([...self::DOCUMENTS, 'ROLE_ACCESS_VERSIONS']);
        $uri = sprintf('/rz-admin/documents/meta/%d/%d', $document->getId(), $translation->getId());

        foreach (['First caption', 'Second caption'] as $name) {
            $crawler = $this->client->request('GET', $uri);
            $form = $crawler->filter('#edit-document-form')->form();
            $form['document_translation[name]'] = $name;
            $this->client->submit($form);
            self::assertResponseRedirects();
        }
        $documentTranslation = $this->translations()->findOneByDocumentAndTranslation($this->reload($document), $this->defaultTranslation());
        self::assertInstanceOf(DocumentTranslation::class, $documentTranslation);
        self::assertSame('Second caption', $documentTranslation->getName());

        // Previewing leaves the translation untouched.
        $input = $this->reverter()->versionInput(Actor::system(), $documentTranslation, 1);
        self::assertSame('First caption', $input?->name);
        self::assertSame('Second caption', $documentTranslation->getName());
        self::assertNull($this->reverter()->versionInput(Actor::system(), $documentTranslation, 99));
        try {
            $this->reverter()->check($this->actor(self::DOCUMENTS), $documentTranslation, 1);
            self::fail('Reverting must require ROLE_ACCESS_VERSIONS.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $crawler = $this->client->request('GET', $uri.'?version=1');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#revert-node-source-form')->form());
        self::assertResponseRedirects();
        self::assertSame('First caption', $this->translations()->findOneByDocumentAndTranslation($this->reload($document), $this->defaultTranslation())?->getName());
    }

    public function testBackofficeLimitationsAndEditUseTheUpdater(): void
    {
        $document = $this->createDocument();
        $document->setMimeType('image/png');
        $this->em()->flush();
        $this->login([...self::LIMITATIONS]);

        $crawler = $this->client->request('GET', sprintf('/rz-admin/documents/limitations/%d', $document->getId()));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="document_limitations"]')->form();
        $form['document_limitations[copyrightValidUntil][date]'] = '2031-02-03';
        $form['document_limitations[copyrightValidUntil][time][hour]'] = '0';
        $form['document_limitations[copyrightValidUntil][time][minute]'] = '0';
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame('2031-02-03', $this->reload($document)->getCopyrightValidUntil()?->format('Y-m-d'));

        $this->login(self::DOCUMENTS);
        $crawler = $this->client->request('GET', sprintf('/rz-admin/documents/edit/%d', $document->getId()));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#edit-document-form')->form();
        $form['document_edit[imageAverageColor]'] = '#00ff00';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $reloaded = $this->reload($document);
        self::assertSame('#00ff00', $reloaded->getImageAverageColor());
        self::assertSame('2031-02-03', $reloaded->getCopyrightValidUntil()?->format('Y-m-d'));
    }

    private function createDocument(string $suffix = '', bool $private = false): Document
    {
        $document = new Document();
        $document->setPrivate($private);
        $document->setFolder(DocumentFolderGenerator::generateFolderName());
        $document->setFilename($this->prefix.$suffix.'.txt');
        $document->setMimeType('text/plain');
        $this->storage()->write((string) $document->getMountPath(), 'content');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function attachToAnswer(Document $document): Document
    {
        $customForm = new CustomForm();
        $customForm->setName($this->prefix.'-form');
        $this->em()->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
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
        // Removed before the document: it cascades to its answers and their attributes.
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $this->reload($document);
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];
        $this->client->loginUser($user, 'main');
    }

    private function reload(Document $document): Document
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $reloaded);

        return $reloaded;
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function updater(): DocumentUpdater
    {
        return static::getContainer()->get(DocumentUpdater::class);
    }

    private function reverter(): DocumentTranslationVersionReverter
    {
        return static::getContainer()->get(DocumentTranslationVersionReverter::class);
    }

    private function translations(): DocumentTranslationRepository
    {
        return static::getContainer()->get(DocumentTranslationRepository::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
