<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostDeletedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office redirection pages and actions grant and deny access from the redirections role, through
 * RedirectionManager. A node-source redirection also requires reading its node-source on the global screen.
 * Node-source redirections managed from the node SEO page only require node base content edition.
 */
final class RedirectionAccessTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLE_SETS = [
        'backend user only' => [],
        'redirections' => ['ROLE_ACCESS_REDIRECTIONS'],
        'nodes' => ['ROLE_ACCESS_NODES'],
        'redirections and nodes' => ['ROLE_ACCESS_REDIRECTIONS', 'ROLE_ACCESS_NODES'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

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
        // Redirections created by requests are looked up by query.
        $created = [];
        foreach ($em->getRepository(Redirection::class)->findAll() as $redirection) {
            if (str_starts_with($redirection->getQuery(), $this->queryPrefix())) {
                $created[] = [Redirection::class, (int) $redirection->getId()];
            }
        }
        foreach ([...$created, ...array_reverse($this->created)] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, 1?: list<string>}>
     */
    public static function pageProvider(): iterable
    {
        yield 'redirection list' => ['/rz-admin/redirections'];
        yield 'redirection add' => ['/rz-admin/redirections/add'];
        yield 'redirection edit' => ['/rz-admin/redirections/edit/{redirection}'];
        // The target node-source must be readable too.
        yield 'node-source redirection edit' => ['/rz-admin/redirections/edit/{nodeRedirection}', ['ROLE_ACCESS_NODES']];
        yield 'node-source redirection delete' => ['/rz-admin/redirections/delete/{nodeRedirection}', ['ROLE_ACCESS_NODES']];
        yield 'redirection delete' => ['/rz-admin/redirections/delete/{redirection}'];
        yield 'redirection bulk delete' => ['/rz-admin/redirections/bulk-delete'];
    }

    /**
     * @dataProvider pageProvider
     *
     * @param list<string> $alsoRequired
     */
    public function testPageIsGrantedFromRedirectionsRoleOnly(string $page, array $alsoRequired = []): void
    {
        $url = strtr($page, [
            '{redirection}' => (string) $this->createRedirection()->getId(),
            '{nodeRedirection}' => (string) $this->createRedirection($this->createSource())->getId(),
        ]);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            $granted = $this->isGranted($roles, ['ROLE_ACCESS_REDIRECTIONS'])
                && ([] === $alsoRequired || $this->isGranted($roles, $alsoRequired));
            self::assertSame(
                $granted ? 200 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testAddIsGrantedFromRedirectionsRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/redirections/add');
            if (!$this->isGranted($roles, ['ROLE_ACCESS_REDIRECTIONS'])) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $query = $this->queryPrefix().'-add-'.++$i;
            $form = $crawler->filter('#add-redirection-form')->form([
                'redirection[query]' => $query,
                'redirection[redirectUri]' => '/',
            ]);
            $this->client->submit($form);

            self::assertResponseRedirects(null, 302, $label);
            self::assertNotNull($this->findRedirection($query), $label);
        }
    }

    public function testEditIsGrantedFromRedirectionsRoleOnly(): void
    {
        $redirection = $this->createRedirection();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/redirections/edit/'.$redirection->getId());
            if (!$this->isGranted($roles, ['ROLE_ACCESS_REDIRECTIONS'])) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $uri = '/edited-'.uniqid();
            $form = $crawler->filter('#edit-redirection-form')->form(['redirection[redirectUri]' => $uri]);
            $this->client->submit($form);

            self::assertResponseRedirects('/rz-admin/redirections/edit/'.$redirection->getId(), 302, $label);
            self::assertSame($uri, $this->findRedirection($redirection->getQuery())?->getRedirectUri(), $label);
        }
    }

    public function testDeleteIsGrantedFromRedirectionsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $redirection = $this->createRedirection();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/redirections/delete/'.$redirection->getId());
            if (!$this->isGranted($roles, ['ROLE_ACCESS_REDIRECTIONS'])) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/redirections', 302, $label);
            self::assertNull($this->findRedirection($redirection->getQuery()), $label);
        }
    }

    public function testBulkDeleteIsGrantedFromRedirectionsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $redirection = $this->createRedirection();
            $this->client->loginUser($this->createUser($roles), 'main');
            // The listing renders the bulk form, with the CSRF token shared by its confirmation form.
            $crawler = $this->client->request('GET', '/rz-admin/redirections');
            $tokenField = $crawler->filter('input[name="bulk-delete[_token]"]');
            $this->client->request('POST', '/rz-admin/redirections/bulk-delete', [
                'bulk-delete' => [
                    'id' => json_encode([$redirection->getId()], flags: JSON_THROW_ON_ERROR),
                    '_token' => $tokenField->count() > 0 ? $tokenField->attr('value') : '',
                ],
            ]);

            if (!$this->isGranted($roles, ['ROLE_ACCESS_REDIRECTIONS'])) {
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findRedirection($redirection->getQuery()), $label);
                continue;
            }
            self::assertResponseRedirects('/rz-admin/redirections', 302, $label);
            self::assertNull($this->findRedirection($redirection->getQuery()), $label);
        }
    }

    public function testDuplicateQueryIsAFormErrorWithoutEffect(): void
    {
        $existing = $this->createRedirection();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_REDIRECTIONS']), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/redirections/add');
        $this->client->submit($crawler->filter('#add-redirection-form')->form([
            'redirection[query]' => $existing->getQuery(),
            'redirection[redirectUri]' => '/duplicate',
        ]));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#add-redirection-form ul.errors li');
        $this->em()->clear();
        self::assertCount(1, $this->em()->getRepository(Redirection::class)->findBy(['query' => $existing->getQuery()]));
        self::assertSame('/', $this->findRedirection($existing->getQuery())?->getRedirectUri());
    }

    public function testCraftedTypeIsNotAServerError(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_REDIRECTIONS']), 'main');

        // An empty type (the select has no such option) falls back to 301.
        $query = $this->queryPrefix().'-empty-type';
        $this->submitAddForm($query, '');
        self::assertResponseRedirects();
        self::assertSame(301, $this->findRedirection($query)?->getType());

        // An unknown type is a form error.
        $query = $this->queryPrefix().'-unknown-type';
        $this->submitAddForm($query, '999');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#add-redirection-form ul.errors li');
        self::assertNull($this->findRedirection($query));
    }

    private function submitAddForm(string $query, string $type): void
    {
        $form = $this->client->request('GET', '/rz-admin/redirections/add')->filter('#add-redirection-form')->form();
        $form->disableValidation()->setValues([
            'redirection[query]' => $query,
            'redirection[redirectUri]' => '/',
            'redirection[type]' => $type,
        ]);
        $this->client->submit($form);
    }

    public function testBulkDeleteWithAnUnreadableTargetRemovesNothing(): void
    {
        $global = $this->createRedirection();
        $node = $this->createRedirection($this->createSource());
        $deleted = self::collectEvents(PostDeletedRedirectionEvent::class);
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_REDIRECTIONS']), 'main');
        $this->submitBulkDelete([$global->getId(), $node->getId()]);

        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $deleted);
        self::assertNotNull($this->findRedirection($global->getQuery()));
        self::assertNotNull($this->findRedirection($node->getQuery()));
    }

    public function testBulkDeleteDispatchesOneEventPerRedirectionAfterFlush(): void
    {
        $redirections = [$this->createRedirection(), $this->createRedirection($this->createSource())];
        $ids = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            PostDeletedRedirectionEvent::class,
            function (PostDeletedRedirectionEvent $event) use (&$ids): void {
                // The flushed removal unsets the id.
                $ids[] = $event->getRedirection()->getId();
            }
        );
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_REDIRECTIONS', 'ROLE_ACCESS_NODES']), 'main');
        $this->submitBulkDelete(array_map(fn (Redirection $redirection) => $redirection->getId(), $redirections));

        self::assertResponseRedirects('/rz-admin/redirections');
        self::assertSame([null, null], $ids);
        foreach ($redirections as $redirection) {
            self::assertNull($this->findRedirection($redirection->getQuery()));
        }
    }

    public function testSeoPageManagesNodeSourceRedirectionsFromNodeEditionOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $source = $this->createSource();
            $url = '/rz-admin/nodes/edit/'.$source->getNode()->getId().'/seo/'.$this->defaultTranslation()->getId();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, ['ROLE_ACCESS_NODES'])) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }

            // Add
            $query = $this->queryPrefix().'-seo-'.++$i;
            $this->client->submit($crawler->filter('form[name="add_redirection"]')->form(['add_redirection[query]' => $query]));
            self::assertResponseRedirects($url.'#manage-redirections', 302, $label);
            $redirection = $this->findRedirection($query);
            self::assertNotNull($redirection, $label);
            self::assertSame($source->getId(), $redirection->getRedirectNodeSource()?->getId(), $label);

            // Edit
            $crawler = $this->client->request('GET', $url);
            $name = 'edit_redirection_'.$redirection->getId();
            $this->client->submit($crawler->filter('form[name="'.$name.'"]')->form([$name.'[query]' => $query.'-edited']));
            self::assertResponseRedirects($url.'#manage-redirections', 302, $label);
            self::assertNotNull($this->findRedirection($query.'-edited'), $label);

            // Delete
            $crawler = $this->client->request('GET', $url);
            $this->client->submit($crawler->filter('form[name="delete_redirection_'.$redirection->getId().'"]')->form());
            self::assertResponseRedirects($url.'#manage-redirections', 302, $label);
            self::assertNull($this->findRedirection($query.'-edited'), $label);
        }
    }

    /**
     * @param list<int|null> $ids
     */
    private function submitBulkDelete(array $ids): void
    {
        // The listing renders the bulk form, with the CSRF token shared by its confirmation form.
        $crawler = $this->client->request('GET', '/rz-admin/redirections');
        $tokenField = $crawler->filter('input[name="bulk-delete[_token]"]');
        $this->client->request('POST', '/rz-admin/redirections/bulk-delete', [
            'bulk-delete' => [
                'id' => json_encode($ids, flags: JSON_THROW_ON_ERROR),
                '_token' => $tokenField->count() > 0 ? $tokenField->attr('value') : '',
            ],
        ]);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $required one of these roles is required
     */
    private function isGranted(array $roles, array $required): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || [] !== array_intersect($required, $roles);
    }

    private function queryPrefix(): string
    {
        return '/redirection-access-'.$this->token;
    }

    private function findRedirection(string $query): ?Redirection
    {
        $this->em()->clear();

        return $this->em()->getRepository(Redirection::class)->findOneBy(['query' => $query]);
    }

    private function createRedirection(?NodesSources $source = null): Redirection
    {
        $redirection = new Redirection();
        $redirection->setQuery($this->queryPrefix().'-'.uniqid());
        if (null !== $source) {
            $redirection->setRedirectNodeSource($source);
        } else {
            $redirection->setRedirectUri('/');
        }
        $this->em()->persist($redirection);
        $this->em()->flush();
        $this->created[] = [Redirection::class, (int) $redirection->getId()];

        return $redirection;
    }

    private function createSource(): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $this->defaultTranslation(),
        );
        $source->getNode()->setNodeName('redirection-access-'.$this->token.'-'.uniqid());
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('redirection-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertNotNull($translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
