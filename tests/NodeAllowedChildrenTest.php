<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\ChildTypePolicy;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicatorService;
use RZ\Roadiz\CoreBundle\Node\NodeFactory;
use RZ\Roadiz\CoreBundle\Node\NodeMoverService;
use RZ\Roadiz\CoreBundle\Node\NodeTranstyperService;
use RZ\Roadiz\CoreBundle\NodeType\Configuration\NodeTypeConfiguration;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The `allowedChildren` node-type rule (dev fixture: Menu allows Menu, MenuLink and Page, while its field proposes
 * ArticleContainer and Fields too): creating, moving, duplicating or pasting a node of another type under it is a
 * violation, the parent stack types are allowed too, transtyping only warns, and the root has no rule.
 */
final class NodeAllowedChildrenTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nac-'.substr(md5(uniqid('', true)), 0, 10);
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
            if (null === $entity) {
                continue;
            }
            if ($entity instanceof Node) {
                foreach ($entity->getChildren() as $child) {
                    $em->remove($child);
                }
            }
            $em->remove($entity);
            $em->flush();
        }

        parent::tearDown();
    }

    public function testConfigurationDistinguishesAbsentFromEmpty(): void
    {
        $process = fn (array $extra) => (new Processor())->processConfiguration(new NodeTypeConfiguration(), [
            'node_type' => ['name' => 'Test', 'displayName' => 'Test', 'fields' => [], ...$extra],
        ])['allowedChildren'];

        self::assertNull($process([]));
        self::assertSame([], $process(['allowedChildren' => []]));
        self::assertSame(['Page'], $process(['allowedChildren' => ['Page']]));
        self::assertSame(['Menu', 'MenuLink', 'Page'], $this->nodeType('Menu')->getAllowedChildren());
        self::assertNull($this->nodeType('Page')->getAllowedChildren());

        $this->expectException(InvalidConfigurationException::class);
        $process(['allowedChildren' => 'Page']);
    }

    public function testCreateRefusesTypesNotAllowed(): void
    {
        $menu = $this->createRoot('Menu');

        $check = $this->creator()->check(Actor::system(), $this->input($menu, 'ArticleContainer'));
        $this->assertViolation($check, 'nodeType', 'ArticleContainer');
        try {
            $this->creator()->create(Actor::system(), $this->input($menu, 'ArticleContainer'));
            self::fail('A node-type not allowed under the parent is refused.');
        } catch (ValidationFailedException $exception) {
            $this->assertViolation(new CheckResult($exception->getViolations()), 'nodeType', 'ArticleContainer');
        }

        // Listed types, a parent stack type, a parent without rule and the root are allowed.
        self::assertTrue($this->creator()->check(Actor::system(), $this->input($menu, 'MenuLink'))->isValid());
        $menu = $this->reload($menu);
        $menu->addStackType($this->nodeType('ArticleContainer'));
        $this->em()->flush();
        self::assertTrue($this->creator()->check(Actor::system(), $this->input($menu, 'ArticleContainer'))->isValid());
        $page = $this->createRoot('Page');
        self::assertTrue($this->creator()->check(Actor::system(), $this->input($page, 'ArticleContainer'))->isValid());
        self::assertTrue($this->creator()->check(Actor::system(), $this->input(null, 'Fields'))->isValid());
        self::assertCount(0, $this->reload($menu)->getChildren());
    }

    public function testBuildIsCheckedAgainstTheRealParent(): void
    {
        $menu = $this->createRoot('Menu');
        $page = $this->createRoot('Page');

        $this->expectException(ValidationFailedException::class);
        $this->creator()->create(
            Actor::system(),
            $this->input($page, 'ArticleContainer'),
            build: fn () => static::getContainer()->get(NodeFactory::class)
                ->create($this->prefix.' built', $this->nodeType('ArticleContainer'), $this->translation(), null, $menu)
                ->getNodeSources()->first() ?: throw new \LogicException('No node-source.'),
        );
    }

    public function testEmptyListRefusesEveryChild(): void
    {
        $menu = $this->createRoot('Menu');
        static::getContainer()->get(DecoratedNodeTypes::class)->get('Menu')?->setAllowedChildren([]);

        $this->assertViolation($this->creator()->check(Actor::system(), $this->input($menu, 'MenuLink')), 'nodeType', 'MenuLink');
        self::assertTrue($this->creator()->check(Actor::system(), $this->input(null, 'MenuLink'))->isValid());
    }

    public function testMoveDuplicateAndPasteRefuseTypesNotAllowed(): void
    {
        $menu = $this->createRoot('Menu');
        $container = $this->createRoot('ArticleContainer');
        $link = $this->createRoot('MenuLink');

        $mover = static::getContainer()->get(NodeMoverService::class);
        $this->assertViolation($mover->check(Actor::system(), $container, new LeafMoveInput($menu, 1.0)), 'parent', 'ArticleContainer');
        self::assertTrue($mover->check(Actor::system(), $link, new LeafMoveInput($menu, 1.0))->isValid());

        $duplicator = static::getContainer()->get(NodeDuplicatorService::class);
        // Paste under a parent.
        $this->assertViolation($duplicator->check(Actor::system(), $container, new LeafMoveInput($menu, 1.0)), 'parent', 'ArticleContainer');
        try {
            $duplicator->duplicate(Actor::system(), $container, new LeafMoveInput($menu, 1.0));
            self::fail('A copy under a parent not allowing its node-type is refused.');
        } catch (ValidationFailedException) {
        }
        self::assertTrue($duplicator->check(Actor::system(), $link, new LeafMoveInput($menu, 1.0))->isValid());

        // Duplicate next to a node placed before the rule: refused, while moving it among its siblings is not.
        $container = $this->reload($container);
        $container->setParent($this->em()->find(Node::class, $menu->getId()));
        $this->em()->flush();
        $this->assertViolation($duplicator->check(Actor::system(), $container), 'parent', 'ArticleContainer');
        self::assertTrue($mover->check(Actor::system(), $container, new LeafMoveInput($container->getParent(), 2.0))->isValid());
    }

    public function testTranstypeOnlyWarns(): void
    {
        $menu = $this->createRoot('Menu');
        $link = $this->creator()->create(Actor::system(), $this->input($menu, 'MenuLink'))->getNode();

        $check = static::getContainer()->get(NodeTranstyperService::class)->check(Actor::system(), $link, $this->nodeType('ArticleContainer'));
        self::assertTrue($check->isValid());
        $translator = static::getContainer()->get(TranslatorInterface::class);
        self::assertContains($translator->trans('node_type.%type%.is.not.allowed.under.parent', ['%type%' => 'ArticleContainer']), $check->warnings);
        // ArticleContainer is still proposed by the Menu field.
        self::assertNotContains($translator->trans('node_type.%type%.is.not.proposed.under.parent', ['%type%' => 'ArticleContainer']), $check->warnings);

        $pageCheck = static::getContainer()->get(NodeTranstyperService::class)->check(Actor::system(), $link, $this->nodeType('Page'));
        self::assertNotContains($translator->trans('node_type.%type%.is.not.allowed.under.parent', ['%type%' => 'Page']), $pageCheck->warnings);
    }

    public function testBackofficeRefusesTypesNotAllowedWithoutServerError(): void
    {
        $menu = $this->createRoot('Menu');
        $container = $this->createRoot('ArticleContainer');
        $this->login();

        // The add-child form only offers allowed node-types, a forged one is a form error.
        $crawler = $this->client->request('GET', '/rz-admin/nodes/add-child/'.$menu->getId());
        self::assertResponseIsSuccessful();
        $choices = $crawler->filter('select[name="childnode[nodeTypeName]"] option')->each(fn ($option) => $option->attr('value'));
        self::assertContains('Page', $choices);
        self::assertNotContains('ArticleContainer', $choices);
        $form = $crawler->filter('form#add-node-form')->form();
        $values = $form->getPhpValues();
        $values['childnode']['title'] = $this->prefix.' forged';
        $values['childnode']['nodeTypeName'] = 'ArticleContainer';
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->reload($menu)->getChildren());

        // Quick add and Ajax move answer 422.
        $token = $this->ajaxToken();
        $this->client->jsonRequest('POST', '/rz-admin/nodes/create', [
            'csrfToken' => $token,
            'nodeTypeName' => 'ArticleContainer',
            'parentNodeId' => $menu->getId(),
            'translationId' => $this->translation()->getId(),
            'tagId' => null,
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/position', [
            'csrfToken' => $token,
            'id' => $container->getId(),
            'newParentId' => $menu->getId(),
            'firstPosition' => true,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->reload($menu)->getChildren());
    }

    /**
     * The children-nodes widget only offers quick add buttons for the allowed node-types, while it keeps displaying
     * the existing children of the other proposed ones.
     */
    public function testChildrenNodesWidgetOnlyOffersAllowedTypes(): void
    {
        $menu = $this->createRoot('Menu');
        $container = $this->createRoot('ArticleContainer');
        // An out-of-rule child, as left by a rule added afterward.
        $this->reload($container)->setParent($this->em()->find(Node::class, $menu->getId()));
        $this->em()->flush();
        $this->login();

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$menu->getId().'/source/'.$this->translation()->getId());
        self::assertResponseIsSuccessful();
        $buttons = $crawler->filter('.children-nodes-widget [data-children-node-type]')->each(fn ($button) => $button->attr('data-children-node-type'));
        self::assertSame(['Menu', 'MenuLink', 'Page'], $buttons);
        self::assertCount(1, $crawler->filter('.children-nodes-tree li[data-node-id="'.$container->getId().'"]'));
    }

    /**
     * A single node-type controller reads the creation violations: a form error, not a server error.
     */
    public function testSingleNodeTypeAddShowsTheViolation(): void
    {
        $this->login();
        $crawler = $this->client->request('GET', '/rz-admin/articles/add');
        self::assertResponseIsSuccessful();
        $containerType = $this->em()->getConnection()->fetchOne("SELECT nodetype_name FROM nodes WHERE node_name = 'articles'");
        self::assertIsString($containerType);
        // Not reset between requests, unlike DecoratedNodeTypes cloned from it.
        static::getContainer()->get(NodeTypes::class)->get($containerType)?->setAllowedChildren([]);

        $form = $crawler->filter('form')->reduce(fn ($form) => $form->filter('input[name$="[title]"]')->count() > 0)->form();
        $titleField = $crawler->filter('input[name$="[title]"]')->attr('name');
        self::assertNotNull($titleField);
        $form[$titleField] = $this->prefix.' article';
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/not allowed under the parent node|n’est pas autorisé sous le nœud parent/', (string) $this->client->getResponse()->getContent());
    }

    private function assertViolation(CheckResult $check, string $path, string $nodeType): void
    {
        self::assertCount(1, $check->violations);
        $violation = $check->violations->get(0);
        self::assertSame($path, $violation->getPropertyPath());
        self::assertSame(ChildTypePolicy::NOT_ALLOWED_ERROR, $violation->getCode());
        self::assertSame(['{{ type }}' => $nodeType], $violation->getParameters());
    }

    private function input(?Node $parent, string $nodeType): NodeCreationInput
    {
        return new NodeCreationInput($this->nodeType($nodeType), $this->translation(), $parent, $this->prefix.' '.uniqid());
    }

    private function createRoot(string $nodeType): Node
    {
        $node = $this->creator()->create(Actor::system(), $this->input(null, $nodeType))->getNode();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function nodeType(string $name): NodeType
    {
        $nodeType = static::getContainer()->get(DecoratedNodeTypes::class)->get($name);
        self::assertInstanceOf(NodeType::class, $nodeType);

        return $nodeType;
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        array_unshift($this->created, [User::class, (int) $user->getId()]);

        $this->client->loginUser($user, 'main');
    }

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
    }

    private function translation(): Translation
    {
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function creator(): NodeCreator
    {
        return static::getContainer()->get(NodeCreator::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
