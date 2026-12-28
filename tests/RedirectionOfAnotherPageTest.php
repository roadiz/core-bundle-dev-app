<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Redirections are matched before pages: from the SEO page of a node, an editor without the redirections role may not
 * redirect the path of a page it may not edit.
 */
final class RedirectionOfAnotherPageTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var array<string, NodesSources> */
    private array $sources = [];

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->sources['chroot'] = $this->createSource('chroot');
        $this->sources['inside'] = $this->createSource('inside', $this->sources['chroot']->getNode());
        $this->sources['sibling'] = $this->createSource('sibling', $this->sources['chroot']->getNode());
        $this->sources['page'] = $this->createSource('page');
        $this->sources['draft'] = $this->createSource('draft', status: NodeStatus::DRAFT);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->em()->clear();
        $nodes = array_map(fn (NodesSources $source) => (int) $source->getNode()->getId(), $this->sources);
        foreach ($this->em()->getRepository(Redirection::class)->findBy(['redirectNodeSource' => array_map(fn (NodesSources $source) => $source->getId(), $this->sources)]) as $redirection) {
            $this->em()->remove($redirection);
        }
        $this->em()->flush();
        foreach ([...array_reverse($this->created), ...array_map(fn (int $id) => [Node::class, $id], array_reverse($nodes))] as [$class, $id]) {
            $entity = $this->em()->find($class, $id);
            if (null !== $entity) {
                $this->em()->remove($entity);
                $this->em()->flush();
            }
        }
        self::getContainer()->get('cache.app')->clear();

        parent::tearDown();
    }

    public function testPathOfAPageOutOfReachIsRefused(): void
    {
        $alias = (new UrlAlias())->setAlias('another-page-alias-'.uniqid())->setNodeSource($this->sources['page']);
        $this->em()->persist($alias);
        $this->em()->flush();
        $this->created[] = [UrlAlias::class, (int) $alias->getId()];
        $name = $this->sources['page']->getNode()->getNodeName();
        $locale = $this->sources['page']->getTranslation()->getPreferredLocale();
        $this->login(['ROLE_ACCESS_NODES'], $this->sources['chroot']->getNode());

        // Every path the page answers to: the node name or alias is its last segment, whatever its case.
        foreach (['/'.$name, '/'.$name.'/', '/'.strtoupper($name), '/'.$locale.'/'.$name, '/any/parent/'.$name, '/'.$alias->getAlias()] as $query) {
            $this->add($query);
            self::assertResponseIsSuccessful($query);
            self::assertSelectorTextContains('form[name="add_redirection"] .rz-message--error', 'a page you cannot edit', $query);
            self::assertNull($this->findId($query), $query);
        }

        // Paths of its own pages, or which answer no page.
        foreach (['/'.$this->sources['sibling']->getNode()->getNodeName(), '/'.$this->sources['draft']->getNode()->getNodeName(), '/'.$name.'-old'] as $query) {
            $this->add($query);
            self::assertResponseRedirects(null, null, $query);
            self::assertNotNull($this->findId($query), $query);
        }

        // Same rule for a new path of an existing redirection.
        $id = $this->findId('/'.$name.'-old');
        self::assertNotNull($id);
        $this->edit($id, '/'.$name);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form[name="edit_redirection_'.$id.'"] .rz-message--error', 'a page you cannot edit');
        self::assertNull($this->findId('/'.$name));
        $this->edit($id, '/'.$name.'-older');
        self::assertResponseRedirects();
        self::assertNotNull($this->findId('/'.$name.'-older'));
    }

    public function testRedirectionManagersAndUnrestrictedEditorsAreNotConcerned(): void
    {
        $name = $this->sources['page']->getNode()->getNodeName();

        $this->login(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_REDIRECTIONS'], $this->sources['chroot']->getNode());
        $this->add('/'.$name);
        self::assertResponseRedirects();

        $this->login(['ROLE_ACCESS_NODES']);
        $this->add('/parent/'.$name);
        self::assertResponseRedirects();
    }

    /**
     * A redirection saved before this rule is kept: its path did not change.
     */
    public function testUnchangedPathIsKept(): void
    {
        $query = '/'.$this->sources['page']->getNode()->getNodeName();
        $redirection = (new Redirection())->setQuery($query)->setRedirectNodeSource($this->sources['inside']);
        $this->em()->persist($redirection);
        $this->em()->flush();
        $this->login(['ROLE_ACCESS_NODES'], $this->sources['chroot']->getNode());

        $this->edit((int) $redirection->getId(), $query);

        self::assertResponseRedirects();
    }

    private function add(string $query): void
    {
        $form = $this->client->request('GET', $this->seoPage())->filter('form[name="add_redirection"]')->form();
        $this->client->submit($form, ['add_redirection[query]' => $query]);
    }

    private function edit(int $id, string $query): void
    {
        $name = 'edit_redirection_'.$id;
        $form = $this->client->request('GET', $this->seoPage())->filter('form[name="'.$name.'"]')->form();
        $this->client->submit($form, [$name.'[query]' => $query]);
    }

    private function seoPage(): string
    {
        $source = $this->sources['inside'];

        return '/rz-admin/nodes/edit/'.$source->getNode()->getId().'/seo/'.$source->getTranslation()->getId();
    }

    private function findId(string $query): ?int
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM redirections WHERE BINARY query = ?', [$query]);

        return false !== $id ? (int) $id : null;
    }

    private function createSource(string $name, ?Node $parent = null, NodeStatus $status = NodeStatus::PUBLISHED): NodesSources
    {
        $container = self::getContainer();
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $container->get(NodeTypes::class)->get('Page') ?? self::fail('Node type is missing.'),
            translation: $container->get(TranslationRepository::class)->findDefault() ?? self::fail('Default translation is missing.'),
            parent: $parent,
        );
        $source->getNode()->setNodeName('another-page-'.$name.'-'.uniqid());
        $source->getNode()->setStatus($status);
        $source->setPublishedAt(new \DateTime('-1 day'));
        $this->em()->flush();

        return $source;
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles, ?Node $chroot = null): void
    {
        $user = new User();
        $user->setUsername('another-page-'.uniqid().'@example.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot(null !== $chroot ? $this->em()->find(Node::class, $chroot->getId()) : null);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];
        $this->client->loginUser($user, 'main');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
