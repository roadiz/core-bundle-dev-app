<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Confirmation messages, redirections, CSRF protection, errors and warnings of the back-office pages that create,
 * edit and delete an entity with its manager. Their access rights are tested with each entity.
 */
final class ManagedCrudBackofficeTest extends WebTestCase
{
    use DoctrineTrait;

    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int|string}> */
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
     * Values and names hold a {token}, unique to each test.
     *
     * @return iterable<string, array{class: class-string, path: string, form: string, values: array<string, string>, edited: array<string, string>, namespace: string, names: array{string, string, string}, duplicate: bool, addQuery?: string}>
     */
    public static function crudProvider(): iterable
    {
        yield 'webhook' => [
            'class' => Webhook::class,
            'path' => '/rz-admin/webhooks',
            'form' => 'webhook',
            'values' => [
                'messageType' => GenericJsonPostMessageInterface::class,
                'description' => 'crud-{token}',
                'uri' => 'https://webhook.invalid/hook',
                'throttleSeconds' => '60',
            ],
            'edited' => ['description' => 'crud-{token}-edited'],
            'namespace' => 'webhook',
            'names' => ['crud-{token}', 'crud-{token}-edited', 'crud-{token}-edited'],
            'duplicate' => false,
        ];
        yield 'redirection' => [
            'class' => Redirection::class,
            'path' => '/rz-admin/redirections',
            'form' => 'redirection',
            'values' => ['query' => '/crud-{token}', 'redirectUri' => '/'],
            'edited' => ['query' => '/crud-{token}-edited'],
            'namespace' => 'redirection',
            'names' => ['/crud-{token}', '/crud-{token}-edited', '/crud-{token}-edited'],
            'duplicate' => true,
        ];
        yield 'node-type decorator' => [
            'class' => NodeTypeDecorator::class,
            'path' => '/rz-admin/node-types/decorators',
            'form' => 'nodetypedecorator',
            'values' => ['property' => NodeTypeDecoratorProperty::NODE_TYPE_FIELD_PLACEHOLDER->value, 'value' => 'crud-{token}'],
            'edited' => ['value' => 'crud-{token}-edited'],
            'namespace' => 'node-types-decorators',
            'names' => array_fill(0, 3, 'Page.content'.NodeTypeDecoratorProperty::NODE_TYPE_FIELD_PLACEHOLDER->value),
            'duplicate' => true,
            'addQuery' => '?nodeTypeName=Page&nodeTypeFieldName=content',
        ];
        yield 'attribute group' => [
            'class' => AttributeGroup::class,
            'path' => '/rz-admin/attributes/groups',
            'form' => 'attribute_group',
            'values' => ['canonicalName' => 'crud-{token}'],
            'edited' => ['canonicalName' => 'crud-{token}-edited'],
            'namespace' => 'attribute_group',
            'names' => ['crud-{token}', 'crud-{token}-edited', 'crud-{token}-edited'],
            'duplicate' => true,
        ];
        yield 'attribute' => [
            'class' => Attribute::class,
            'path' => '/rz-admin/attributes',
            'form' => 'attribute',
            'values' => ['code' => 'crud-{token}'],
            'edited' => ['code' => 'crud-{token}-edited'],
            'namespace' => 'attribute',
            'names' => ['crud-{token}', 'crud-{token}-edited', 'crud-{token}-edited'],
            'duplicate' => true,
        ];
        yield 'custom form' => [
            'class' => CustomForm::class,
            'path' => '/rz-admin/custom-forms',
            'form' => 'customform',
            'values' => ['displayName' => 'crud-{token}', 'email' => 'custom-form@test.test'],
            'edited' => ['displayName' => 'crud-{token}-edited'],
            'namespace' => 'custom-form',
            // The name does not follow the display name.
            'names' => ['crud-{token}', 'crud-{token}', 'crud-{token}'],
            'duplicate' => true,
        ];
        yield 'group' => [
            'class' => Group::class,
            'path' => '/rz-admin/groups',
            'form' => 'group',
            'values' => ['name' => 'crud-{token}'],
            'edited' => ['name' => 'crud-{token}-edited'],
            'namespace' => 'group',
            'names' => ['crud-{token}', 'crud-{token}-edited', 'crud-{token}-edited'],
            'duplicate' => true,
        ];
        yield 'setting group' => [
            'class' => SettingGroup::class,
            'path' => '/rz-admin/setting-groups',
            'form' => 'setting_group',
            'values' => ['name' => 'crud-{token}'],
            'edited' => ['name' => 'crud-{token}-edited'],
            'namespace' => 'settingGroup',
            'names' => ['crud-{token}', 'crud-{token}-edited', 'crud-{token}-edited'],
            'duplicate' => true,
        ];
        yield 'realm' => [
            'class' => Realm::class,
            'path' => '/rz-admin/realms',
            'form' => 'realm',
            'values' => [
                'name' => 'crud_{token}',
                'type' => RealmInterface::TYPE_ROLE,
                'behaviour' => RealmInterface::BEHAVIOUR_DENY,
                'role' => 'ROLE_ACCESS_REALMS',
            ],
            'edited' => ['name' => 'crud_{token}_edited'],
            'namespace' => 'realms',
            'names' => ['crud_{token}', 'crud_{token}_edited', 'crud_{token}_edited'],
            'duplicate' => true,
        ];
    }

    /**
     * @param class-string                  $class
     * @param array<string, string>         $values
     * @param array<string, string>         $edited
     * @param array{string, string, string} $names  shown by the creation, edition and deletion messages
     *
     * @dataProvider crudProvider
     */
    public function testEntityIsCreatedEditedAndDeleted(
        string $class,
        string $path,
        string $form,
        array $values,
        array $edited,
        string $namespace,
        array $names,
        bool $duplicate,
        string $addQuery = '',
    ): void {
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');
        $add = $path.'/add'.$addQuery;
        $count = $this->em()->getRepository($class)->count([]);

        // Creation
        $this->submitWithoutCsrfToken($form, $this->openForm($add, $form, $values));
        $this->assertRefused();
        self::assertSame($count, $this->em()->getRepository($class)->count([]));

        $this->client->submit($this->openForm($add, $form, $values));
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^'.preg_quote($path, '#').'/edit/[^/?]+$#', $location, $this->client->getCrawler()->filter('.errors')->text(''));
        $id = basename($location);
        $this->created[] = [$class, $id];
        $names = array_map(fn (string $name): string => strtr($name, ['{token}' => $this->token]), $names);
        $this->assertConfirmed('%namespace%.%item%.was_created', $namespace, $names[0]);

        if ($duplicate) {
            // Refused by the manager: the error is shown in the form.
            $this->client->submit($this->openForm($add, $form, $values));
            $this->assertRefused();
            self::assertSelectorExists('form[name="'.$form.'"] .uk-alert-danger');
            self::assertSame($count + 1, $this->em()->getRepository($class)->count([]));
        }

        // Edition
        $this->submitWithoutCsrfToken($form, $this->openForm($location, $form, $edited));
        $this->assertRefused();

        $this->client->submit($this->openForm($location, $form, $edited));
        self::assertResponseRedirects($location);
        $this->assertConfirmed('%namespace%.%item%.was_updated', $namespace, $names[1]);

        $this->client->submit($this->openForm($location.'?referer=/rz-admin/crud', $form, []));
        self::assertResponseRedirects('/rz-admin/crud');
        $this->assertConfirmed('%namespace%.%item%.was_updated', $namespace, $names[1]);

        // Deletion
        $delete = $path.'/delete/'.$id;
        $this->submitWithoutCsrfToken('form', $this->openForm($delete, 'form', []));
        $this->assertRefused();
        self::assertSame($count + 1, $this->em()->getRepository($class)->count([]));
        self::assertSelectorNotExists('.uk-alert-warning');

        $this->client->submit($this->openForm($delete, 'form', []));
        self::assertResponseRedirects($path.(NodeTypeDecorator::class === $class ? '/' : ''));
        $this->assertConfirmed('%namespace%.%item%.was_deleted', $namespace, $names[2]);
        self::assertSame($count, $this->em()->getRepository($class)->count([]));

        // An unknown entity is not found, whatever the rights of the user.
        $this->client->loginUser($this->createUser([]), 'main');
        foreach ([$location, $delete] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('GET', $add);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function warningProvider(): iterable
    {
        yield 'attribute holding values' => ['attribute'];
        yield 'attribute group holding attributes' => ['attribute group'];
        yield 'custom form holding answers' => ['custom form'];
        yield 'group holding members' => ['group'];
        yield 'realm holding nodes' => ['realm'];
        yield 'setting group holding settings' => ['setting group'];
    }

    /**
     * @dataProvider warningProvider
     */
    public function testDeletionPageShowsTheWarningsOfTheManager(string $case): void
    {
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');
        $url = match ($case) {
            'attribute' => '/rz-admin/attributes/delete/'.$this->createUsedAttribute()->getId(),
            'attribute group' => '/rz-admin/attributes/groups/delete/'.$this->createUsedAttributeGroup()->getId(),
            'custom form' => '/rz-admin/custom-forms/delete/'.$this->createAnsweredCustomForm()->getId(),
            'group' => '/rz-admin/groups/delete/'.$this->createGroupWithMember()->getId(),
            'realm' => '/rz-admin/realms/delete/'.$this->createUsedRealm()->getId(),
            'setting group' => '/rz-admin/setting-groups/delete/'.$this->createUsedSettingGroup()->getId(),
            default => throw new \LogicException($case),
        };
        $crawler = $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.uk-alert-warning'));
        self::assertStringContainsString('1', $crawler->filter('.uk-alert-warning')->text());
    }

    /**
     * @param array<string, string> $values
     */
    private function openForm(string $url, string $name, array $values): Form
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $fields = [];
        foreach ($values as $field => $value) {
            $fields[$name.'['.$field.']'] = strtr($value, ['{token}' => $this->token]);
        }

        return $crawler->filter('input[name="'.$name.'[_token]"]')->closest('form')?->form($fields) ?? self::fail('No form on '.$url);
    }

    private function submitWithoutCsrfToken(string $name, Form $form): void
    {
        $form->remove($name.'[_token]');
        // A deletion form is submitted by its token alone.
        $values = $form->getPhpValues() ?: [$name => ['_token' => 'invalid']];
        $this->client->request($form->getMethod(), $form->getUri(), $values);
    }

    private function assertRefused(): void
    {
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->client->getRequest()->getSession()->getFlashBag()->peek('confirm'));
    }

    private function assertConfirmed(string $message, string $namespace, string $name): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $locale = $this->client->getRequest()->getLocale();
        $session = $this->client->getRequest()->getSession();

        self::assertSame(
            ['confirm' => [$translator->trans($message, [
                '%item%' => $name,
                '%namespace%' => $translator->trans($namespace, locale: $locale),
            ], locale: $locale)]],
            $session->getFlashBag()->all()
        );
        // Back-office pages do not consume messages: the next ones start from an empty bag.
        $session->save();
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function save(object $entity): object
    {
        $this->em()->persist($entity);
        $this->em()->flush();
        $this->created[] = [$entity::class, $entity->getId()];

        return $entity;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('crud-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);

        return $this->save($user);
    }

    private function createNode(): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        return $this->save($container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation)
            ->getNode());
    }

    private function createUsedAttribute(): Attribute
    {
        $node = $this->createNode();
        $attribute = $this->save((new Attribute())->setCode('crud-'.$this->token));
        $value = (new AttributeValue())->setAttribute($attribute);
        $value->setAttributable($node);
        $this->save($value);

        return $attribute;
    }

    private function createUsedAttributeGroup(): AttributeGroup
    {
        $group = $this->save((new AttributeGroup())->setCanonicalName('crud-'.$this->token));
        $this->save((new Attribute())->setCode('crud-'.$this->token)->setGroup($group));
        $this->em()->clear();

        return $group;
    }

    private function createAnsweredCustomForm(): CustomForm
    {
        $customForm = new CustomForm();
        $customForm->setDisplayName('crud-'.$this->token);
        $this->save($customForm);
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('192.0.2.1');
        $answer->setSubmittedAt(new \DateTime());
        $this->save($answer);

        return $customForm;
    }

    private function createGroupWithMember(): Group
    {
        $group = new Group();
        $group->setName('crud-'.$this->token);
        $this->save($group);
        $this->createUser([])->addGroup($group);
        $this->em()->flush();

        return $group;
    }

    private function createUsedRealm(): Realm
    {
        $realm = new Realm();
        $realm->setName('crud-'.$this->token);
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRole('ROLE_ACCESS_REALMS');
        $this->save($realm);
        $realmNode = new RealmNode();
        $realmNode->setNode($this->createNode());
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $this->save($realmNode);

        return $realm;
    }

    private function createUsedSettingGroup(): SettingGroup
    {
        $group = (new SettingGroup())->setName('crud-'.$this->token);
        $this->save($group);
        $this->save((new Setting())->setName('crud_'.$this->token)->setSettingGroup($group));

        return $group;
    }
}
