<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Explorer\RoleExplorerProvider;
use App\Tests\Explorer\UndeclaredExplorerProvider;
use App\Tests\Helper\DoctrineTrait;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\RozierBundle\TranslateAssistant\Exception\TranslateAssistantAccountException;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantInput;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantInterface;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantOutput;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantUsage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Minor back-office access rules: document and custom form usages, explorer providers, redirections after a form,
 * folder deletion, translate assistant and state-changing actions.
 */
final class BackofficeMinorAccessTest extends WebTestCase
{
    use DoctrineTrait;

    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Reverse order: users first, then children before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testDocumentUsageOnlyListsReadableNodes(): void
    {
        $document = (new Document())
            ->setFilename('usage-'.$this->token.'.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('usage-test');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        $chroot = $this->createSource('chroot')->getNode();
        $inside = $this->createSource('inside', $chroot);
        $outside = $this->createSource('outside');
        foreach ([$inside, $outside] as $source) {
            $source->addDocumentsByFields((new NodesSourcesDocuments($source, $document))->setFieldName('images'));
        }
        $this->em()->flush();
        // Reload the document usages from database.
        $this->em()->clear();
        $this->login(['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_NODES'], $chroot);

        $this->client->request('GET', '/rz-admin/documents/usage/'.$document->getId());

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($inside->getTitle() ?? '', $content);
        self::assertStringNotContainsString($outside->getTitle() ?? '', $content);
    }

    public function testCustomFormUsageOnlyListsReadableNodes(): void
    {
        $customForm = new CustomForm();
        $customForm->setName('usage-'.$this->token);
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        $chroot = $this->createSource('cf-chroot')->getNode();
        $inside = $this->createSource('cf-inside', $chroot);
        $outside = $this->createSource('cf-outside');
        foreach ([$inside, $outside] as $source) {
            $this->em()->persist((new NodesCustomForms($source->getNode(), $customForm))->setFieldName('form'));
        }
        $this->em()->flush();
        // Reload the custom form usages from database.
        $this->em()->clear();
        $this->login(['ROLE_ACCESS_CUSTOMFORMS', 'ROLE_ACCESS_NODES'], $chroot);

        $this->client->request('GET', '/rz-admin/custom-forms/usage/'.$customForm->getId());

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($inside->getTitle() ?? '', $content);
        self::assertStringNotContainsString($outside->getTitle() ?? '', $content);
    }

    public function testExplorerProviderRequiresItsDeclaredRole(): void
    {
        $this->login([]);

        foreach (['explore', 'list'] as $action) {
            $this->client->request('GET', '/rz-admin/ajax/provider/'.$action, [
                'providerClass' => RoleExplorerProvider::class,
                'ids' => [1],
            ]);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testExplorerProviderAllowsUserWithDeclaredRole(): void
    {
        $this->login(['ROLE_ACCESS_SETTINGS']);

        $this->client->request('GET', '/rz-admin/ajax/provider/explore', [
            'providerClass' => RoleExplorerProvider::class,
        ]);
        self::assertResponseIsSuccessful();
    }

    public function testExplorerProviderWithoutDeclaredRoleOnlyRequiresBackendUser(): void
    {
        $this->login([]);

        foreach (['explore', 'list'] as $action) {
            $this->client->request('GET', '/rz-admin/ajax/provider/'.$action, [
                'providerClass' => UndeclaredExplorerProvider::class,
                'ids' => [1],
            ]);
            self::assertResponseIsSuccessful();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function externalRefererProvider(): iterable
    {
        yield 'protocol-relative' => ['//evil.example/path'];
        yield 'backslash' => ['/\\evil.example/path'];
        // Browsers drop tabs and newlines from URLs: "/\t/evil.example" becomes "//evil.example".
        yield 'tab' => ["/\t/evil.example/path"];
        yield 'newline' => ["/\n/evil.example/path"];
    }

    /**
     * @dataProvider externalRefererProvider
     */
    public function testFormRedirectionIgnoresExternalReferer(string $referer): void
    {
        $this->login(['ROLE_ACCESS_SETTINGS']);

        $this->addSettingGroup($referer);

        self::assertResponseRedirects();
        self::assertStringNotContainsString('evil.example', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testFormRedirectionIgnoresRefererWithTrailingNewline(): void
    {
        $this->login(['ROLE_ACCESS_SETTINGS']);

        $this->addSettingGroup("/rz-admin/settings\n");

        self::assertResponseRedirects();
        self::assertStringNotContainsString("\n", (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testFormRedirectionFollowsLocalReferer(): void
    {
        $this->login(['ROLE_ACCESS_SETTINGS']);

        $this->addSettingGroup('/rz-admin/settings');

        self::assertResponseRedirects('/rz-admin/settings');
    }

    public function testFolderDeletionRequiresDeleteRole(): void
    {
        $folder = (new Folder())->setFolderName('delete-'.$this->token);
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        $this->login(['ROLE_ACCESS_DOCUMENTS']);
        $this->client->request('GET', '/rz-admin/folders/delete/'.$folder->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testFolderDeletionWithDeleteRole(): void
    {
        $folder = (new Folder())->setFolderName('delete-ok-'.$this->token);
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        $this->login(['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_DELETE']);
        $this->client->request('GET', '/rz-admin/folders/delete/'.$folder->getId());
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function crossSiteHeadersProvider(): iterable
    {
        yield 'cross-site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site']];
        yield 'same-site' => [['HTTP_SEC_FETCH_SITE' => 'same-site']];
        yield 'no fetch metadata nor origin' => [[]];
        yield 'foreign origin without fetch metadata' => [['HTTP_ORIGIN' => 'http://evil.example']];
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function sameOriginHeadersProvider(): iterable
    {
        yield 'fetch metadata' => [['HTTP_SEC_FETCH_SITE' => 'same-origin']];
        // HTTP back-office on a non-localhost host, or Safari before 16.4: no Fetch Metadata.
        yield 'origin without fetch metadata' => [['HTTP_ORIGIN' => 'http://localhost']];
    }

    /**
     * @dataProvider crossSiteHeadersProvider
     *
     * @param array<string, string> $headers
     */
    public function testTranslateAssistantRefusesCrossSiteRequests(array $headers): void
    {
        $this->stubTranslateAssistant();
        $this->login([]);

        foreach (['translate', 'rephrase'] as $action) {
            $this->client->request('POST', '/rz-admin/translate-assistant/'.$action, [
                'text' => 'Bonjour',
                'targetLang' => 'en',
            ], [], $headers);
            self::assertResponseStatusCodeSame(400);
        }
    }

    /**
     * @dataProvider sameOriginHeadersProvider
     *
     * @param array<string, string> $headers
     */
    public function testTranslateAssistantAcceptsSameOriginRequests(array $headers): void
    {
        $this->stubTranslateAssistant();
        $this->login([]);

        foreach (['translate', 'rephrase'] as $action) {
            $this->client->request('POST', '/rz-admin/translate-assistant/'.$action, [
                'text' => 'Bonjour',
                'targetLang' => 'en',
            ], [], $headers);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Hello', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testTranslateAssistantFailuresAre503(): void
    {
        $assistant = $this->createStub(TranslateAssistantInterface::class);
        $assistant->method('translate')->willThrowException(new TranslateAssistantAccountException('API key is required.'));
        static::getContainer()->set(TranslateAssistantInterface::class, $assistant);
        $this->login([]);

        $this->client->request('POST', '/rz-admin/translate-assistant/translate', [
            'text' => 'Bonjour',
            'targetLang' => 'en',
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(503);
    }

    public function testRemoveStackTypeRequiresPostWithCsrfToken(): void
    {
        $node = $this->createSource('stack')->getNode();
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Article');
        self::assertNotNull($nodeType);
        // Stack types are only listed on nodes hiding their children.
        $node->setHidingChildren(true);
        $node->addStackType($nodeType);
        $this->em()->flush();
        $url = '/rz-admin/nodes/edit/'.$node->getId().'/stacktype/Article/remove';
        $this->login(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING']);

        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', $url);
        self::assertResponseStatusCodeSame(400);
        self::assertCount(1, $this->reload(Node::class, (int) $node->getId())->getStackTypes());

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$node->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action="'.$url.'"]')->form());
        self::assertResponseRedirects();
        self::assertCount(0, $this->reload(Node::class, (int) $node->getId())->getStackTypes());
    }

    public function testCustomFormDuplicationRequiresPostWithCsrfToken(): void
    {
        $customForm = (new CustomForm())->setName('duplicate-'.$this->token);
        $customForm->setDisplayName('Duplicate '.$this->token);
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];
        $url = '/rz-admin/custom-forms/duplicate/'.$customForm->getId();
        $this->login(['ROLE_ACCESS_CUSTOMFORMS', 'ROLE_ACCESS_CUSTOMFORMS_DELETE']);

        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', $url);
        self::assertResponseStatusCodeSame(400);

        $crawler = $this->client->request('GET', '/rz-admin/custom-forms/edit/'.$customForm->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action="'.$url.'"]')->form());
        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#/custom-forms/edit/(\d+)$#', $location);
        preg_match('#/custom-forms/edit/(\d+)$#', $location, $matches);
        self::assertNotSame((string) $customForm->getId(), $matches[1]);
        $this->created[] = [CustomForm::class, (int) $matches[1]];
    }

    public function testRandomDocumentRequiresPostWithCsrfToken(): void
    {
        $folder = (new Folder())->setFolderName('random-'.$this->token);
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];
        $url = '/rz-admin/documents/random/'.$folder->getId();
        $this->login(['ROLE_ACCESS_DOCUMENTS']);

        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', $url);
        self::assertResponseStatusCodeSame(400);

        $crawler = $this->client->request('GET', '/rz-admin/documents/'.$folder->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[action="'.$url.'"] input[name="_token"]'));
    }

    private function addSettingGroup(string $referer): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/setting-groups/add');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form#add-settingGroup-form')->form();
        $values = $form->getPhpValues();
        $name = 'referer-'.uniqid();
        $formName = array_key_first($values);
        $values[$formName]['name'] = $name;
        $this->client->request('POST', '/rz-admin/setting-groups/add?referer='.rawurlencode($referer), $values);

        $settingGroup = $this->em()->getRepository(SettingGroup::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(SettingGroup::class, $settingGroup);
        $this->created[] = [SettingGroup::class, (int) $settingGroup->getId()];
    }

    private function stubTranslateAssistant(): void
    {
        static::getContainer()->set(TranslateAssistantInterface::class, new class implements TranslateAssistantInterface {
            #[\Override]
            public function translate(TranslateAssistantInput $translatorDto): TranslateAssistantOutput
            {
                return new TranslateAssistantOutput($translatorDto->text, 'Hello', 'fr', $translatorDto->targetLang);
            }

            #[\Override]
            public function rephrase(TranslateAssistantInput $translatorDto): TranslateAssistantOutput
            {
                return $this->translate($translatorDto);
            }

            #[\Override]
            public function supportRephrase(): bool
            {
                return true;
            }

            #[\Override]
            public function usage(): ?TranslateAssistantUsage
            {
                return null;
            }
        });
    }

    private function createSource(string $suffix, ?Node $parent = null): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->setTitle('minor-'.$this->token.'-'.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function reload(string $class, int $id): object
    {
        $this->em()->clear();
        $entity = $this->em()->find($class, $id);
        self::assertInstanceOf($class, $entity);

        return $entity;
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles, ?Node $chroot = null): void
    {
        $user = new User();
        $user->setUsername('minor-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        if (null !== $chroot) {
            $user->setChroot($this->em()->find(Node::class, $chroot->getId()));
        }
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }
}
