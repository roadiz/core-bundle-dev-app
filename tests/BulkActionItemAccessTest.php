<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemFactoryInterface;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminWithBulkController;
use RZ\Roadiz\RozierBundle\Controller\RedirectionController;
use RZ\Roadiz\RozierBundle\Form\RedirectionType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Bulk actions check each selected item: node-type admin controllers vote the
 * node right matching the action, while a bulk controller that defines no item
 * check keeps its role-only behaviour.
 */
final class BulkActionItemAccessTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var array<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        try {
            $em = $this->em();
            $em->clear();
            foreach (array_reverse($this->created) as [$class, $id]) {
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

    public function testNodeTypeBulkDeleteRequiresNodeDeletionRight(): void
    {
        $article = $this->createArticle();
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), 'main');

        $this->submitBulk('/rz-admin/articles/list', '/rz-admin/articles/bulk-delete', 'bulk-delete', [$article->getId()]);

        self::assertResponseStatusCodeSame(403);
        $this->em()->clear();
        self::assertSame(NodeStatus::PUBLISHED, $this->em()->find(Node::class, $article->getNode()->getId())?->getStatus());
    }

    public function testNodeTypeBulkUnpublishRequiresNodeStatusRight(): void
    {
        $article = $this->createArticle();
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), 'main');

        $this->submitBulk('/rz-admin/articles/list', '/rz-admin/articles/bulk-unpublish', 'bulk-unpublish', [$article->getId()]);

        self::assertResponseStatusCodeSame(403);
        $this->em()->clear();
        self::assertSame(NodeStatus::PUBLISHED, $this->em()->find(Node::class, $article->getNode()->getId())?->getStatus());
    }

    public function testNodeTypeBulkActionsWithNodeRights(): void
    {
        $toUnpublish = $this->createArticle();
        $toDelete = $this->createArticle();
        $this->client->loginUser($this->createUser([
            'ROLE_BACKEND_USER',
            'ROLE_ACCESS_NODES',
            'ROLE_ACCESS_NODES_DELETE',
            'ROLE_ACCESS_NODES_STATUS',
        ]), 'main');

        $this->submitBulk('/rz-admin/articles/list', '/rz-admin/articles/bulk-unpublish', 'bulk-unpublish', [$toUnpublish->getId()]);
        self::assertResponseRedirects('/rz-admin/articles/list');

        $this->submitBulk('/rz-admin/articles/list', '/rz-admin/articles/bulk-delete', 'bulk-delete', [$toDelete->getId()]);
        self::assertResponseRedirects('/rz-admin/articles/list');

        $this->em()->clear();
        self::assertSame(NodeStatus::DRAFT, $this->em()->find(Node::class, $toUnpublish->getNode()->getId())?->getStatus());
        self::assertSame(NodeStatus::DELETED, $this->em()->find(Node::class, $toDelete->getNode()->getId())?->getStatus());
    }

    public function testThirdPartyBulkControllerWithoutItemCheckKeepsRoleOnlyBehaviour(): void
    {
        // A third-party bulk controller that only implements the abstract methods.
        $container = self::getContainer();
        $controller = new class($container->get('form.factory'), $container->get(ExplorerItemFactoryInterface::class), $container->get('router'), $container->get(EntityListManagerFactoryInterface::class), $container->get('doctrine'), $container->get('translator'), $container->get(LogTrail::class), $container->get('event_dispatcher')) extends AbstractAdminWithBulkController {
            public function __construct(
                FormFactoryInterface $formFactory,
                ExplorerItemFactoryInterface $explorerItemFactory,
                UrlGeneratorInterface $urlGenerator,
                EntityListManagerFactoryInterface $entityListManagerFactory,
                ManagerRegistry $managerRegistry,
                TranslatorInterface $translator,
                LogTrail $logTrail,
                EventDispatcherInterface $eventDispatcher,
            ) {
                parent::__construct($formFactory, $explorerItemFactory, $urlGenerator, $entityListManagerFactory, $managerRegistry, $translator, $logTrail, $eventDispatcher);
            }

            protected function supports(PersistableInterface $item): bool
            {
                return $item instanceof Redirection;
            }

            protected function getNamespace(): string
            {
                return 'redirection';
            }

            protected function createEmptyItem(Request $request): PersistableInterface
            {
                return new Redirection();
            }

            protected function getTemplateFolder(): string
            {
                return '@RoadizRozier/redirections';
            }

            protected function getRequiredRole(): string
            {
                return 'ROLE_ACCESS_REDIRECTIONS';
            }

            protected function getEntityClass(): string
            {
                return Redirection::class;
            }

            protected function getFormType(): string
            {
                return RedirectionType::class;
            }

            protected function getDefaultRouteName(): string
            {
                return 'redirectionsHomePage';
            }

            protected function getEditRouteName(): string
            {
                return 'redirectionsEditPage';
            }

            protected function getBulkDeleteRouteName(): string
            {
                return 'redirectionsBulkDeletePage';
            }

            protected function getEntityName(PersistableInterface $item): string
            {
                return (string) $item->getId();
            }
        };
        $controller->setContainer($container);
        $container->set(RedirectionController::class, $controller);

        $redirection = new Redirection();
        $redirection->setQuery('/bulk-third-party-'.uniqid());
        $redirection->setRedirectUri('/');
        $this->em()->persist($redirection);
        $this->em()->flush();
        $this->created[] = [Redirection::class, (int) $redirection->getId()];

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER']), 'main');
        $this->submitBulk('/rz-admin/redirections', '/rz-admin/redirections/bulk-delete', 'bulk-delete', [$redirection->getId()]);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_REDIRECTIONS']), 'main');
        $this->submitBulk('/rz-admin/redirections', '/rz-admin/redirections/bulk-delete', 'bulk-delete', [$redirection->getId()]);
        self::assertResponseRedirects('/rz-admin/redirections');

        $this->em()->clear();
        self::assertNull($this->em()->find(Redirection::class, $redirection->getId()));
    }

    /**
     * @param array<int|string> $ids
     */
    private function submitBulk(string $listPath, string $path, string $formName, array $ids): void
    {
        // The listing renders every bulk form, with the CSRF token shared by its confirmation form.
        $crawler = $this->client->request('GET', $listPath);
        $tokenField = $crawler->filter(sprintf('input[name="%s[_token]"]', $formName));
        $token = $tokenField->count() > 0 ? $tokenField->attr('value') : '';
        $this->client->request('POST', $path, [$formName => ['id' => json_encode($ids), '_token' => $token]]);
    }

    private function createArticle(): NodesSources
    {
        $container = self::getContainer();
        $translation = $container->get(TranslationRepository::class)->findDefault();
        $nodeTypes = $container->get(NodeTypes::class);
        $generator = $container->get(UniqueNodeGenerator::class);
        $articleType = $nodeTypes->get('Article');
        self::assertNotNull($translation);
        self::assertNotNull($articleType);

        // Shadow root expected by the node-type admin controller of the dev application.
        $shadowRoot = $container->get(AllStatusesNodeRepository::class)->findOneByNodeName('articles');
        if (null === $shadowRoot) {
            $shadowRoot = $generator->generate(nodeType: $articleType, translation: $translation, flush: false)->getNode();
            $shadowRoot->setNodeName('articles');
            $this->em()->flush();
            $this->created[] = [Node::class, (int) $shadowRoot->getId()];
        }

        $article = $generator->generate(nodeType: $articleType, translation: $translation, parent: $shadowRoot, flush: false);
        $article->getNode()->setStatus(NodeStatus::PUBLISHED);
        $article->setPublishedAt(new \DateTime());
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $article->getNode()->getId()];

        return $article;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('bulk-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
