<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office node-type decorator pages grant and deny access from the node-types role:
 * each page keeps the exact roles it required before going through NodeTypeDecoratorVoter.
 * Decorators created by these tests are recognized by their value.
 */
final class NodeTypeDecoratorAccessTest extends WebTestCase
{
    private const string BASE = '/rz-admin/node-types/decorators';

    private const array ROLE_SETS = [
        'backend user only' => [],
        'nodes setting' => ['ROLE_ACCESS_NODES_SETTING'],
        'node-types' => ['ROLE_ACCESS_NODETYPES'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private string $token;

    /** @var list<int> */
    private array $users = [];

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
        foreach ($em->getRepository(NodeTypeDecorator::class)->findAll() as $decorator) {
            if (str_starts_with((string) $decorator->getStringValue(), $this->valuePrefix())) {
                $em->remove($decorator);
            }
        }
        foreach ($this->users as $id) {
            $user = $em->find(User::class, $id);
            if (null !== $user) {
                $em->remove($user);
            }
        }
        $em->flush();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'decorator list' => [self::BASE.'/'];
        yield 'decorator add on node-type' => [self::BASE.'/add?nodeTypeName=Page'];
        yield 'decorator add on field' => [self::BASE.'/add?nodeTypeName=Page&nodeTypeFieldName=content'];
        yield 'decorator edit' => [self::BASE.'/edit/{decorator}'];
        yield 'decorator delete' => [self::BASE.'/delete/{decorator}'];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromNodeTypesRoleOnly(string $page): void
    {
        $url = strtr($page, ['{decorator}' => (string) $this->createDecorator()->getId()]);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            self::assertSame(
                $this->isGranted($roles) ? 200 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testEditPageShowsDeleteActionToGrantedUsers(): void
    {
        $decorator = $this->createDecorator();

        foreach (self::ROLE_SETS as $label => $roles) {
            if (!$this->isGranted($roles)) {
                continue;
            }
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', self::BASE.'/edit/'.$decorator->getId());

            self::assertCount(1, $crawler->filter('[data-action-menu] a[href="'.self::BASE.'/delete/'.$decorator->getId().'"]'), $label);
        }
    }

    public function testAddPageShowsNoDeleteAction(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');
        $crawler = $this->client->request('GET', self::BASE.'/add?nodeTypeName=Page');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-action-menu] a'));
    }

    public function testAddIsGrantedFromNodeTypesRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $url = self::BASE.'/add?nodeTypeName=Page&nodeTypeFieldName=content';
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['nodetypedecorator' => [
                    'property' => NodeTypeDecoratorProperty::NODE_TYPE_FIELD_PLACEHOLDER->value,
                    'value' => $this->valuePrefix().'-denied',
                ]]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNull($this->findDecorator($this->valuePrefix().'-denied'), $label);
                continue;
            }
            $value = $this->valuePrefix().'-add-'.++$i;
            $form = $crawler->filter('#edit-nodetypedecorator-form')->form([
                'nodetypedecorator[property]' => NodeTypeDecoratorProperty::NODE_TYPE_FIELD_PLACEHOLDER->value,
                'nodetypedecorator[value]' => $value,
            ]);
            $this->client->submit($form);

            self::assertResponseRedirects(null, 302, $label);
            $created = $this->findDecorator($value);
            self::assertNotNull($created, $label);
            self::assertSame('Page.content', $created->getPath(), $label);
            // A decorator path and property are unique: free them for the next role set.
            $this->em()->remove($created);
            $this->em()->flush();
        }
    }

    public function testEditIsGrantedFromNodeTypesRoleOnly(): void
    {
        $decorator = $this->createDecorator();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $url = self::BASE.'/edit/'.$decorator->getId();
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['nodetypedecorator' => ['value' => $this->valuePrefix().'-denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNull($this->findDecorator($this->valuePrefix().'-denied'), $label);
                continue;
            }
            $value = $this->valuePrefix().'-edited-'.uniqid();
            $form = $crawler->filter('#edit-nodetypedecorator-form')->form(['nodetypedecorator[value]' => $value]);
            $this->client->submit($form);

            self::assertResponseRedirects(null, 302, $label);
            self::assertSame($decorator->getId(), $this->findDecorator($value)?->getId(), $label);
        }
    }

    /**
     * The property select submits the form (NodeTypeDecoratorManager saves it): the value field follows the new
     * property and drops the former text, only field properties are offered for a field, and a value the field refuses
     * is shown as an error, nothing saved.
     */
    public function testPropertyChangeRebuildsTheValueField(): void
    {
        $decorator = $this->createDecorator();
        $id = (int) $decorator->getId();
        $url = self::BASE.'/edit/'.$id;
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_NODETYPES']), 'main');

        try {
            $crawler = $this->client->request('GET', $url);
            $this->client->submit($crawler->filter('#edit-nodetypedecorator-form')->form([
                'nodetypedecorator[property]' => NodeTypeDecoratorProperty::NODE_TYPE_FIELD_MAX_LENGTH->value,
            ]));
            self::assertResponseRedirects();
            $this->em()->clear();
            $stored = $this->em()->find(NodeTypeDecorator::class, $id);
            self::assertSame([NodeTypeDecoratorProperty::NODE_TYPE_FIELD_MAX_LENGTH, null], [$stored?->getProperty(), $stored?->getValue()]);

            $crawler = $this->client->request('GET', $url);
            self::assertCount(1, $crawler->filter('input[type="number"][name="nodetypedecorator[value]"]'));
            self::assertCount(0, $crawler->filter('select[name="nodetypedecorator[property]"] option[value="color"]'));
            $this->client->submit($crawler->filter('#edit-nodetypedecorator-form')->form(['nodetypedecorator[value]' => 'abc']));
            self::assertResponseIsSuccessful();
            $this->em()->clear();
            self::assertNull($this->em()->find(NodeTypeDecorator::class, $id)?->getValue());
        } finally {
            $this->em()->getConnection()->delete('node_type_decorators', ['id' => $id]);
        }
    }

    public function testDeleteIsGrantedFromNodeTypesRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $decorator = $this->createDecorator();
            $value = (string) $decorator->getStringValue();
            $url = self::BASE.'/delete/'.$decorator->getId();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['form' => []]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findDecorator($value), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects(null, 302, $label);
            self::assertNull($this->findDecorator($value), $label);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || \in_array('ROLE_ACCESS_NODETYPES', $roles, true);
    }

    private function valuePrefix(): string
    {
        return 'ntd-access-'.$this->token;
    }

    private function findDecorator(string $value): ?NodeTypeDecorator
    {
        $this->em()->clear();

        return $this->em()->getRepository(NodeTypeDecorator::class)->findOneBy(['value' => $value]);
    }

    private function createDecorator(): NodeTypeDecorator
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertInstanceOf(NodeType::class, $nodeType);
        $decorator = NodeTypeDecorator::withNodeType(
            $nodeType,
            $nodeType->getFieldByName('content'),
            NodeTypeDecoratorProperty::NODE_TYPE_FIELD_PLACEHOLDER,
            $this->valuePrefix().'-'.uniqid(),
        );
        $this->em()->persist($decorator);
        $this->em()->flush();

        return $decorator;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('ntd-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
