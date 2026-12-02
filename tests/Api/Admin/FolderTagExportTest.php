<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/tags/{id}/export` and `GET /api/admin/folders/{id}/export?depth=&locale[]=`: a
 * tag or folder and its descendants, each as its item, nested in `children`; each folder holds
 * its readable documents as document items.
 */
final class FolderTagExportTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['documents' => [], 'folders' => [], 'custom_forms' => [], 'tags' => []];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apiexport'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $types = ['ids' => ArrayParameterType::INTEGER];
        $connection->executeStatement('DELETE FROM documents_folders WHERE document_id IN (:ids)', ['ids' => [0, ...$this->created['documents']]], $types);
        $connection->executeStatement('DELETE FROM tags_translations_documents WHERE document_id IN (:ids)', ['ids' => [0, ...$this->created['documents']]], $types);
        foreach (['custom_forms', 'documents', 'tags', 'folders'] as $table) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...array_reverse($this->created[$table])]], $types);
        }

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        $folder = $this->createFolder('auth');
        foreach (['/api/admin/tags/'.$this->tagId('themes').'/export', '/api/admin/folders/'.$folder->getId().'/export'] as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    public function testReadAccessIsRequired(): void
    {
        $folder = $this->createFolder('access');
        // READ refused: the item is not revealed.
        foreach (['/api/admin/tags/'.$this->tagId('themes').'/export', '/api/admin/folders/'.$folder->getId().'/export'] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::USER_MANAGER)['secret']]);
            self::assertProblemJson(404);
        }
        foreach (['tags', 'folders'] as $resource) {
            foreach ([(string) \PHP_INT_MAX, 'abc'] as $id) {
                self::createClient()->request('GET', '/api/admin/'.$resource.'/'.$id.'/export', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
                self::assertProblemJson(404);
            }
        }
    }

    public function testReadOnlyTokenReads(): void
    {
        $folder = $this->createFolder('readonly');
        foreach (['/api/admin/tags/'.$this->tagId('themes').'/export', '/api/admin/folders/'.$folder->getId().'/export'] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);
            self::assertResponseIsSuccessful();
        }
    }

    /**
     * Each exported tag is the tag item (translations and their documents, opaque when not
     * readable) with its children.
     */
    public function testTagExportNestsTagItems(): void
    {
        $themesId = $this->tagId('themes');
        $public = $this->createDocument('public.pdf');
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true));
        $this->useInTag($public, 'api');
        $this->useInTag($attachment, 'api');

        $themes = $this->get('/api/admin/tags/'.$themesId.'/export', Persona::EDITOR);

        self::assertSame('/api/admin/tags/'.$themesId.'/export', $themes['@id']);
        self::assertSame('AdminTagExport', $themes['@type']);
        $item = $this->get('/api/admin/tags/'.$themesId, Persona::EDITOR);
        self::assertEqualsCanonicalizing([...array_keys($item), 'children'], array_keys($themes));
        self::assertSame(self::content($item), self::content($themes));

        // Default depth: the children, not their own children.
        self::assertSame($this->tagChildIds($themesId), array_column($themes['children'], 'id'));
        foreach ($themes['children'] as $child) {
            self::assertSame('/api/admin/tags/'.$child['id'].'/export', $child['@id']);
            self::assertNull($child['children']);
            self::assertSame(self::content($this->get('/api/admin/tags/'.$child['id'], Persona::EDITOR)), self::content($child));
        }
        $api = $themes['children'][array_search($this->tagId('api'), array_column($themes['children'], 'id'), true)];
        self::assertSame([
            ['id' => $public->getId(), 'label' => $this->token.'_public.pdf', 'accessible' => true],
            ['id' => $attachment->getId(), 'label' => null, 'accessible' => false],
        ], $api['translations'][0]['documents']);
        self::assertStringNotContainsString($this->token.'_answer', (string) self::getClient()->getResponse()->getContent());
    }

    public function testTagDepth(): void
    {
        $themesId = $this->tagId('themes');

        self::assertNull($this->get('/api/admin/tags/'.$themesId.'/export?depth=0', Persona::EDITOR)['children']);
        $themes = $this->get('/api/admin/tags/'.$themesId.'/export?depth=5', Persona::EDITOR);
        // The leaves are loaded: no children, not "not loaded".
        self::assertSame([[], [], [], []], array_column($themes['children'], 'children'));
    }

    public function testTagLocaleFilter(): void
    {
        $uri = '/api/admin/tags/'.$this->tagId('themes').'/export';
        $locales = fn (array $tag): array => array_column($tag['translations'], 'locale');

        $all = $this->get($uri, Persona::EDITOR);
        self::assertSame(['en', 'fr'], $locales($all));
        self::assertSame(['en', 'fr'], $locales($all['children'][0]));

        $french = $this->get($uri.'?locale[]=fr', Persona::EDITOR);
        self::assertSame(['fr'], $locales($french));
        self::assertSame(['fr'], $locales($french['children'][0]));
        self::assertSame('Themes', $french['translations'][0]['name']);
        self::assertSame(['en'], $locales($this->get($uri.'?locale=en', Persona::EDITOR)));
        self::assertSame(['en', 'fr'], $locales($this->get($uri.'?locale[]=fr&locale[]=en', Persona::EDITOR)));
    }

    /**
     * Each exported folder is the folder item with its documents, as document items: private
     * documents as on the document item, custom form answer attachments only with
     * CustomFormAnswerVoter::READ, raw copies never.
     */
    public function testFolderExport(): void
    {
        $parent = $this->createFolder('parent', name: 'Parent folder', position: 1);
        $second = $this->createFolder('second', $parent, position: 2);
        $first = $this->createFolder('first', $parent, position: 1);
        $grandChild = $this->createFolder('grandchild', $first);
        $public = $this->createDocument('public.pdf', name: 'Public document', folders: [$parent, $first]);
        $private = $this->createDocument('private.pdf', private: true, folders: [$first]);
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true, folders: [$first]));
        $this->createDocument('raw.jpg', mimeType: 'image/jpeg', raw: true, folders: [$first]);
        $deep = $this->createDocument('deep.pdf', folders: [$grandChild]);

        $export = $this->get('/api/admin/folders/'.$parent->getId().'/export', Persona::EDITOR);

        self::assertSame('/api/admin/folders/'.$parent->getId().'/export', $export['@id']);
        self::assertSame('AdminFolderExport', $export['@type']);
        $item = $this->get('/api/admin/folders/'.$parent->getId(), Persona::EDITOR);
        self::assertEqualsCanonicalizing([...array_keys($item), 'documents', 'children'], array_keys($export));
        self::assertSame(self::content($item), self::content($export));

        self::assertSame([$public->getId()], array_column($export['documents'], 'id'));
        $document = $export['documents'][0];
        self::assertSame('/api/admin/documents/'.$public->getId(), $document['@id']);
        self::assertSame(self::content($this->get('/api/admin/documents/'.$public->getId(), Persona::EDITOR)), self::content($document));
        self::assertSame('http://localhost/files/apitest/'.$this->token.'_public.pdf', $document['url']);

        self::assertSame([$first->getId(), $second->getId()], array_column($export['children'], 'id'));
        [$firstExport, $secondExport] = $export['children'];
        self::assertSame([$public->getId(), $private->getId()], array_column($firstExport['documents'], 'id'));
        // A private document never has a public URL.
        self::assertNull($firstExport['documents'][1]['url']);
        self::assertSame([], $secondExport['documents']);
        // Default depth: the sub-folders, not their own children.
        self::assertNull($firstExport['children']);
        self::assertNull($secondExport['children']);
        self::assertStringNotContainsString($this->token.'_answer', (string) self::getClient()->getResponse()->getContent());
        self::assertStringNotContainsString($this->token.'_raw', (string) self::getClient()->getResponse()->getContent());

        // ROLE_ACCESS_CUSTOMFORMS reads the attachment.
        $admin = $this->get('/api/admin/folders/'.$parent->getId().'/export', Persona::ADMIN);
        self::assertSame([$public->getId(), $private->getId(), $attachment->getId()], array_column($admin['children'][0]['documents'], 'id'));

        $deepExport = $this->get('/api/admin/folders/'.$parent->getId().'/export?depth=2', Persona::EDITOR);
        self::assertSame([$grandChild->getId()], array_column($deepExport['children'][0]['children'], 'id'));
        self::assertSame([$deep->getId()], array_column($deepExport['children'][0]['children'][0]['documents'], 'id'));
        self::assertNull($deepExport['children'][0]['children'][0]['children']);
        // A folder without children is loaded: no children, not "not loaded".
        self::assertSame([], $deepExport['children'][1]['children']);

        // Depth 0: the folder and its own documents only.
        $root = $this->get('/api/admin/folders/'.$parent->getId().'/export?depth=0', Persona::EDITOR);
        self::assertNull($root['children']);
        self::assertSame([$public->getId()], array_column($root['documents'], 'id'));
    }

    public function testFolderLocaleFilter(): void
    {
        $folder = $this->createFolder('locale', name: 'Locale folder');
        $em = $this->em();
        $em->persist((new FolderTranslation($em->find(Folder::class, $folder->getId()), $this->translation('fr')))->setName('Dossier'));
        $document = $this->createDocument('locale.pdf', name: 'Document', folders: [$folder]);
        $em->persist((new DocumentTranslation())
            ->setName('Document FR')
            ->setDocument($em->find(Document::class, $document->getId()))
            ->setTranslation($this->translation('fr')));
        $em->flush();
        $uri = '/api/admin/folders/'.$folder->getId().'/export';
        $locales = fn (array $item): array => array_column($item['translations'], 'locale');

        $all = $this->get($uri, Persona::EDITOR);
        self::assertSame(['en', 'fr'], $locales($all));
        self::assertSame(['en', 'fr'], $locales($all['documents'][0]));

        $french = $this->get($uri.'?locale[]=fr', Persona::EDITOR);
        self::assertSame([['locale' => 'fr', 'name' => 'Dossier']], $french['translations']);
        self::assertSame(['fr'], $locales($french['documents'][0]));
        self::assertSame('Document FR', $french['documents'][0]['translations'][0]['name']);
        self::assertSame(['en'], $locales($this->get($uri.'?locale=en', Persona::EDITOR)['documents'][0]));
    }

    public function testInvalidParametersAre400(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $folder = $this->createFolder('invalid');
        foreach (['/api/admin/tags/'.$this->tagId('themes').'/export', '/api/admin/folders/'.$folder->getId().'/export'] as $uri) {
            foreach (['depth=abc', 'depth=-1', 'depth=01', 'depth[]=1', 'locale[]=xx', 'locale[]=en&locale[]=xx', 'locale[a]=en'] as $query) {
                self::createClient()->request('GET', $uri.'?'.$query, ['auth_bearer' => $secret]);
                self::assertProblemJson(400);
            }
        }
    }

    /**
     * A tag subtree larger than `roadiz_api.admin.tree_max_nodes` (lowered in the test
     * environment) is refused before its tags are loaded.
     */
    public function testTooLargeTagSubtreeIs422(): void
    {
        $max = $this->maxNodes();
        $em = $this->em();
        $parent = (new Tag())->setTagName($this->token.'-wide');
        $em->persist($parent);
        $em->flush();
        $this->created['tags'][] = (int) $parent->getId();
        for ($i = 0; $i < $max; ++$i) {
            $tag = (new Tag())->setTagName($this->token.'-wide-'.$i)->setParent($parent);
            $em->persist($tag);
            $em->flush();
            $this->created['tags'][] = (int) $tag->getId();
        }

        self::createClient()->request('GET', '/api/admin/tags/'.$parent->getId().'/export', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        $problem = self::assertProblemJson(422);
        self::assertStringContainsString((string) $max, (string) ($problem['detail'] ?? ''));
        // The tag alone fits.
        $this->get('/api/admin/tags/'.$parent->getId().'/export?depth=0', Persona::EDITOR);
    }

    /**
     * Folders and their documents count towards `roadiz_api.admin.tree_max_nodes`; documents the
     * user may not read are not counted.
     */
    public function testTooLargeFolderExportIs422(): void
    {
        $max = $this->maxNodes();
        $folder = $this->createFolder('documents');
        for ($i = 1; $i < $max; ++$i) {
            $this->createDocument('bulk'.$i.'.pdf', folders: [$folder]);
        }
        $this->attachToAnswer($this->createDocument('answer.pdf', private: true, folders: [$folder]));
        $uri = '/api/admin/folders/'.$folder->getId().'/export';

        // The attachment is not readable without ROLE_ACCESS_CUSTOMFORMS: max items.
        self::assertCount($max - 1, $this->get($uri, Persona::EDITOR)['documents']);
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        $problem = self::assertProblemJson(422);
        self::assertStringContainsString((string) $max, (string) ($problem['detail'] ?? ''));

        $wide = $this->createFolder('wide');
        for ($i = 0; $i < $max; ++$i) {
            $this->createFolder('wide-'.$i, $wide);
        }
        self::createClient()->request('GET', '/api/admin/folders/'.$wide->getId().'/export', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(422);
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed> the item content, without its JSON-LD keys, documents and children
     */
    private static function content(array $item): array
    {
        return array_diff_key($item, array_flip(['@context', '@id', '@type', 'documents', 'children']));
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $response = self::createClient()->request('GET', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');

        return $response->toArray();
    }

    private function maxNodes(): int
    {
        $max = self::getContainer()->getParameter('roadiz_api.admin.tree_max_nodes');
        self::assertIsInt($max);

        return $max;
    }

    private function createFolder(string $folderName, ?Folder $parent = null, ?string $name = null, float $position = 0.0): Folder
    {
        $em = $this->em();
        $folder = (new Folder())->setFolderName($this->token.'-'.$folderName);
        $folder->setPosition($position);
        if (null !== $parent) {
            $folder->setParent($em->find(Folder::class, $parent->getId()));
        }
        $em->persist($folder);
        if (null !== $name) {
            $em->persist((new FolderTranslation($folder, $this->translation('en')))->setName($name));
        }
        $em->flush();
        $this->created['folders'][] = (int) $folder->getId();

        return $folder;
    }

    /**
     * @param list<Folder> $folders
     */
    private function createDocument(
        string $filename,
        string $mimeType = 'application/pdf',
        bool $private = false,
        bool $raw = false,
        ?string $name = null,
        array $folders = [],
    ): Document {
        $em = $this->em();
        $document = (new Document())
            ->setFilename($this->token.'_'.$filename)
            ->setMimeType($mimeType)
            ->setFolder('apitest')
            ->setPrivate($private)
            ->setRaw($raw);
        $em->persist($document);
        if (null !== $name) {
            $em->persist((new DocumentTranslation())
                ->setName($name)
                ->setDocument($document)
                ->setTranslation($this->translation('en')));
        }
        foreach ($folders as $folder) {
            $em->find(Folder::class, $folder->getId())?->addDocument($document);
        }
        $em->flush();
        $this->created['documents'][] = (int) $document->getId();

        return $document;
    }

    /**
     * Attaches the document to the answer of a new custom form.
     */
    private function attachToAnswer(Document $document): Document
    {
        $em = $this->em();
        $customForm = (new CustomForm())->setDisplayName('Attachment '.$this->token);
        $em->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
        $customForm->addField($field);
        $em->persist($field);

        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $em->persist($answer);
        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($em->getReference(Document::class, $document->getId()));
        $em->persist($attribute);
        $em->flush();
        // Custom form removal cascades to its answers and their attributes.
        $this->created['custom_forms'][] = (int) $customForm->getId();

        return $document;
    }

    private function useInTag(Document $document, string $tagName): void
    {
        $em = $this->em();
        $tagTranslation = $em->getRepository(TagTranslation::class)->findOneBy(['tag' => $this->tagId($tagName), 'translation' => $this->translation('en')]);
        self::assertInstanceOf(TagTranslation::class, $tagTranslation);
        $position = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM tags_translations_documents WHERE tag_translation_id = ?', [$tagTranslation->getId()]);
        $em->persist((new TagTranslationDocuments($tagTranslation, $em->getReference(Document::class, $document->getId())))->setPosition($position + 1));
        $em->flush();
    }

    /**
     * @return list<int> ids of the children of the tag, in tree order
     */
    private function tagChildIds(int $tagId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM tags WHERE parent_tag_id = ? ORDER BY position, id', [$tagId]));
    }

    private function tagId(string $tagName): int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name = ?', [$tagName]);
        self::assertNotFalse($id, $tagName.' tag is missing: load fixtures first.');

        return (int) $id;
    }

    private function translation(string $locale): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
