<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\ActorTrait;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostCreatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostDeletedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostUpdatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\UrlAlias\UrlAliasCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\UrlAlias\UrlAliasDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\UrlAlias\UrlAliasUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeSeoManager;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionInput;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionManager;
use RZ\Roadiz\CoreBundle\Repository\RedirectionRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeSeoManager and RedirectionManager vote for an explicit actor (EDIT_BASE_CONTENT on the target node-source,
 * or RedirectionVoter and READ on it; RedirectionVoter for a global redirection), check without any effect, validate on detached copies and dispatch
 * their events after the flush, inside the transaction. The back-office node SEO page goes through them.
 */
final class NodeSeoManagerTest extends WebTestCase
{
    use ActorTrait;
    use DoctrineTrait;
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nsm-'.substr(md5(uniqid('', true)), 0, 10);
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

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $source = $this->createSource('check');
        $alias = $this->seo()->addAlias(Actor::system(), $source, $this->prefix.'-alias');
        $redirection = $this->createRedirection($this->prefix.'-ro', $source);
        $events = [
            self::collectEvents(UrlAliasCreatedEvent::class),
            self::collectEvents(UrlAliasUpdatedEvent::class),
            self::collectEvents(UrlAliasDeletedEvent::class),
            self::collectEvents(PostCreatedRedirectionEvent::class),
            self::collectEvents(PostUpdatedRedirectionEvent::class),
            self::collectEvents(PostDeletedRedirectionEvent::class),
        ];
        $actor = $this->actor(self::ROLES, readOnly: true);
        $input = new RedirectionInput(query: '/'.$this->prefix.'-new', redirectNodeSource: $source);

        self::assertSame(
            ['url_aliases/new/alias' => ['from' => null, 'to' => $this->prefix.'-other']],
            $this->seo()->checkAddAlias($actor, $source, $this->prefix.' Other')->changes
        );
        self::assertSame(
            [sprintf('url_aliases/%s/alias', $alias->getId()) => ['from' => $this->prefix.'-alias', 'to' => $this->prefix.'-renamed']],
            $this->seo()->checkUpdateAlias($actor, $alias, $this->prefix.'-renamed')->changes
        );
        self::assertTrue($this->seo()->checkRemoveAlias($actor, $alias)->isValid());
        self::assertTrue($this->redirections()->checkCreate($actor, $input)->isValid());
        self::assertTrue($this->redirections()->checkDelete($actor, $redirection)->isValid());
        foreach ([
            fn () => $this->seo()->addAlias($actor, $source, $this->prefix.'-other'),
            fn () => $this->seo()->updateAlias($actor, $alias, $this->prefix.'-renamed'),
            fn () => $this->seo()->removeAlias($actor, $alias),
            fn () => $this->redirections()->create($actor, $input),
            fn () => $this->redirections()->update($actor, $redirection, $input),
            fn () => $this->redirections()->delete($actor, $redirection),
        ] as $write) {
            try {
                $write();
                self::fail('A read-only actor must not change aliases nor redirections.');
            } catch (ReadOnlyActorException) {
            }
        }

        foreach ($events as $collected) {
            self::assertCount(0, $collected);
        }
        $this->em()->clear();
        self::assertSame($this->prefix.'-alias', $this->em()->find(UrlAlias::class, $alias->getId())?->getAlias());
        self::assertNotNull($this->em()->find(Redirection::class, $redirection->getId()));
    }

    public function testTargetSourceIsVoted(): void
    {
        $chroot = $this->createSource('chroot');
        $inside = $this->createSource('inside', $chroot->getNode());
        $chrooted = $this->actor(self::ROLES, chroot: $chroot->getNode());

        foreach ([
            'no nodes role' => [$this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_REDIRECTIONS']), $inside],
            'chroot itself' => [$chrooted, $chroot],
        ] as $label => [$actor, $source]) {
            foreach ([
                fn () => $this->seo()->checkAddAlias($actor, $source, $this->prefix.'-denied'),
                fn () => $this->redirections()->checkCreate($actor, new RedirectionInput(query: '/'.$this->prefix.'-denied', redirectNodeSource: $source)),
            ] as $check) {
                try {
                    $check();
                    self::fail($label.': changing the node-source URLs must be denied.');
                } catch (AccessDeniedException) {
                }
            }
        }

        // ROLE_ACCESS_REDIRECTIONS is not required for a redirection to a node-source.
        self::assertTrue($this->seo()->checkAddAlias($chrooted, $inside, $this->prefix.'-inside-alias')->isValid());
        self::assertTrue($this->redirections()->checkCreate($chrooted, new RedirectionInput(query: '/'.$this->prefix.'-inside', redirectNodeSource: $inside))->isValid());
    }

    public function testRedirectionsRoleNeedsReadOnTargetSource(): void
    {
        $chroot = $this->createSource('read-chroot');
        $inside = $this->createSource('read-inside', $chroot->getNode());
        $redirection = $this->createRedirection($this->prefix.'-read', $chroot);
        $input = new RedirectionInput(query: '/'.$this->prefix.'-read-new', redirectNodeSource: $chroot);

        // Its chroot is readable but its URL is not editable: the redirections role is required.
        $reader = $this->actor([...self::ROLES, 'ROLE_ACCESS_REDIRECTIONS'], chroot: $chroot->getNode());
        self::assertTrue($this->redirections()->checkCreate($reader, $input)->isValid());
        self::assertTrue($this->redirections()->checkUpdate($reader, $redirection, RedirectionInput::fromRedirection($redirection))->isValid());
        self::assertTrue($this->redirections()->checkDelete($reader, $redirection)->isValid());

        // A source outside its chroot is not readable.
        $outsider = $this->actor([...self::ROLES, 'ROLE_ACCESS_REDIRECTIONS'], chroot: $inside->getNode());
        foreach ([
            fn () => $this->redirections()->checkCreate($outsider, $input),
            fn () => $this->redirections()->checkUpdate($outsider, $redirection, RedirectionInput::fromRedirection($redirection)),
            fn () => $this->redirections()->checkDelete($outsider, $redirection),
        ] as $i => $check) {
            try {
                $check();
                self::fail($i.': a redirection to an unreadable node-source must be denied.');
            } catch (AccessDeniedException) {
            }
        }
    }

    /**
     * Redirections are matched before pages: editing the target node is not enough to redirect the path of a page the
     * actor may not edit.
     */
    public function testPathOfAPageOutOfReachIsNotRedirectedFromTheNodeEdition(): void
    {
        $chroot = $this->createSource('path-chroot');
        $inside = $this->createSource('path-inside', $chroot->getNode());
        $sibling = $this->createSource('path-sibling', $chroot->getNode());
        $draft = $this->createSource('path-draft');
        $page = $this->createSource('path-page');
        foreach ([$inside, $sibling, $page] as $published) {
            $published->getNode()->setStatus(NodeStatus::PUBLISHED);
        }
        $this->em()->flush();
        $alias = $this->seo()->addAlias(Actor::system(), $page, $this->prefix.'-path-alias')->getAlias();
        $locale = $page->getTranslation()->getPreferredLocale();
        $name = $page->getNode()->getNodeName();
        $chrooted = $this->actor(self::ROLES, chroot: $chroot->getNode());
        $check = fn (Actor $actor, string $query) => $this->redirections()->checkCreate($actor, new RedirectionInput(query: $query, redirectNodeSource: $inside));

        // Every path the page answers to: the node name or alias is its last segment, whatever its case.
        foreach (['/', '/'.$locale, '/'.$name, '/'.$name.'/', '/'.strtoupper($name), '/'.$locale.'/'.$name, '/any/parent/'.$name, '/'.$alias] as $query) {
            $violations = $check($chrooted, $query)->violations;
            self::assertCount(1, $violations, $query);
            self::assertSame('query', $violations->get(0)->getPropertyPath());
            self::assertTrue($check($this->actor([...self::ROLES, 'ROLE_ACCESS_REDIRECTIONS'], chroot: $chroot->getNode()), $query)->isValid(), $query);
            self::assertTrue($check($this->actor(self::ROLES), $query)->isValid(), $query);
        }
        // Paths of its own pages, or which answer no page. A stored query is compared to the decoded path: an encoded
        // one matches no request for the page.
        foreach (['/'.$sibling->getNode()->getNodeName(), '/'.$draft->getNode()->getNodeName(), '/'.$name.'-old', '/'.str_replace('-', '%2D', $name)] as $query) {
            self::assertTrue($check($chrooted, $query)->isValid(), $query);
        }

        // Same rule for a new query; an unchanged one is kept.
        $redirection = $this->createRedirection($name, $inside);
        $input = RedirectionInput::fromRedirection($redirection);
        $input->redirectNodeSource = $sibling;
        self::assertTrue($this->redirections()->checkUpdate($chrooted, $redirection, $input)->isValid());
        $input->query = '/'.$name.'/';
        self::assertFalse($this->redirections()->checkUpdate($chrooted, $redirection, $input)->isValid());
        try {
            $this->redirections()->update($chrooted, $redirection, $input);
            self::fail('The path of another page must be refused.');
        } catch (ValidationFailedException) {
        }
    }

    public function testAliasMustBeAValidUnusedNodeName(): void
    {
        $source = $this->createSource('unique');
        $other = $this->createSource('other');
        $alias = $this->seo()->addAlias(Actor::system(), $source, $this->prefix.'-taken');

        foreach ([
            'node name' => $other->getNode()->getNodeName(),
            'alias' => $this->prefix.'-taken',
            'blank' => '',
            'too long' => str_repeat('a', 251),
        ] as $label => $value) {
            self::assertFalse($this->seo()->checkAddAlias(Actor::system(), $other, $value)->isValid(), $label);
        }
        try {
            $this->seo()->addAlias(Actor::system(), $other, $this->prefix.'-taken');
            self::fail('An alias must not be used twice.');
        } catch (ValidationFailedException) {
        }

        $unchanged = $this->seo()->checkUpdateAlias(Actor::system(), $alias, $this->prefix.' Taken');
        self::assertTrue($unchanged->isValid());
        self::assertSame([], $unchanged->changes);
        self::assertFalse($this->seo()->checkUpdateAlias(Actor::system(), $alias, $other->getNode()->getNodeName())->isValid());
    }

    public function testAliasEventsAreDispatchedAfterFlushInsideTransaction(): void
    {
        $source = $this->createSource('events');
        $connection = $this->em()->getConnection();
        $seen = [];
        foreach ([UrlAliasCreatedEvent::class, UrlAliasUpdatedEvent::class] as $eventClass) {
            static::getContainer()->get('event_dispatcher')->addListener(
                $eventClass,
                function (UrlAliasCreatedEvent|UrlAliasUpdatedEvent $event) use ($connection, &$seen): void {
                    $alias = $event->getUrlAlias();
                    $seen[] = [
                        $connection->isTransactionActive(),
                        $connection->fetchOne('SELECT alias FROM url_aliases WHERE id = ?', [$alias->getId()]),
                    ];
                }
            );
        }
        static::getContainer()->get('event_dispatcher')->addListener(
            UrlAliasDeletedEvent::class,
            function () use ($connection, &$seen): void {
                $seen[] = [
                    $connection->isTransactionActive(),
                    $connection->fetchOne('SELECT COUNT(*) FROM url_aliases WHERE alias = ?', [$this->prefix.'-renamed']),
                ];
            }
        );

        $alias = $this->seo()->addAlias(Actor::system(), $source, $this->prefix.' Event alias');
        $this->seo()->updateAlias(Actor::system(), $alias, $this->prefix.'-renamed');
        $this->seo()->removeAlias(Actor::system(), $alias);

        self::assertEquals([[true, $this->prefix.'-event-alias'], [true, $this->prefix.'-renamed'], [true, 0]], $seen);
        self::assertCount(0, $source->getUrlAliases());
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasInfoThatContains($this->prefix.'-renamed'));
    }

    public function testGlobalRedirectionIsVotedByRedirectionVoter(): void
    {
        $input = new RedirectionInput(query: '/'.$this->prefix.'-global', redirectUri: 'https://example.test/');
        try {
            $this->redirections()->checkCreate($this->actor(self::ROLES), $input);
            self::fail('A global redirection requires ROLE_ACCESS_REDIRECTIONS.');
        } catch (AccessDeniedException) {
        }
        $actor = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_REDIRECTIONS']);
        $created = self::collectEvents(PostCreatedRedirectionEvent::class);
        $updated = self::collectEvents(PostUpdatedRedirectionEvent::class);
        $deleted = self::collectEvents(PostDeletedRedirectionEvent::class);

        $redirection = $this->redirections()->create($actor, $input);
        $this->created[] = [Redirection::class, (int) $redirection->getId()];
        self::assertCount(1, $created);

        self::assertFalse($this->redirections()->checkCreate($actor, $input)->isValid(), 'duplicate query');
        self::assertFalse($this->redirections()->checkCreate($actor, new RedirectionInput(query: '/'.$this->prefix.'-307', redirectUri: '/', type: 307))->isValid(), 'type');
        $unchanged = $this->redirections()->checkUpdate($actor, $redirection, RedirectionInput::fromRedirection($redirection));
        self::assertTrue($unchanged->isValid());
        self::assertSame([], $unchanged->changes);

        $this->redirections()->update($actor, $redirection, new RedirectionInput(query: $input->query, redirectUri: $input->redirectUri, type: 302));
        self::assertCount(1, $updated);
        self::assertSame(302, $redirection->getType());

        $this->redirections()->delete($actor, $redirection);
        self::assertCount(1, $deleted);
        self::assertCount(1, $created);
        $this->em()->clear();
        self::assertNull($this->em()->find(Redirection::class, $deleted[0]->getRedirection()->getId() ?? 0));
    }

    public function testBackofficeSeoPageGoesThroughServices(): void
    {
        $source = $this->createSource('page');
        $translation = $this->createTranslation();
        $aliasCreated = self::collectEvents(UrlAliasCreatedEvent::class);
        $aliasDeleted = self::collectEvents(UrlAliasDeletedEvent::class);
        $created = self::collectEvents(PostCreatedRedirectionEvent::class);
        $deleted = self::collectEvents(PostDeletedRedirectionEvent::class);
        $this->login(self::ROLES);
        $nodeId = $source->getNode()->getId();
        $url = sprintf('/rz-admin/nodes/edit/%s/seo/%s', $nodeId, $source->getTranslation()->getId());
        $addAlias = 'add_urlalias_'.$nodeId;

        // A language without a node-source is a form error.
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter(sprintf('form[name="%s"]', $addAlias))->form([
            $addAlias.'[alias]' => $this->prefix.'-missing',
            $addAlias.'[translation]' => (string) $translation->getId(),
        ]));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $aliasCreated);

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter(sprintf('form[name="%s"]', $addAlias))->form([
            $addAlias.'[alias]' => $this->prefix.'-page-alias',
            $addAlias.'[translation]' => (string) $source->getTranslation()->getId(),
        ]));
        self::assertResponseRedirects($url.'#manage-aliases');
        self::assertCount(1, $aliasCreated);
        $aliasId = $aliasCreated[0]->getUrlAlias()->getId();

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('form[name="add_redirection"]')->form([
            'add_redirection[query]' => '/'.$this->prefix.'-page',
        ]));
        self::assertResponseRedirects($url.'#manage-redirections');
        self::assertCount(1, $created);
        $redirections = static::getContainer()->get(RedirectionRepository::class)->findByNode($source->getNode());
        self::assertCount(1, $redirections);
        $this->created[] = [Redirection::class, (int) $redirections[0]->getId()];

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter(sprintf('form[name="delete_redirection_%s"]', $redirections[0]->getId()))->form());
        self::assertResponseRedirects($url.'#manage-redirections');
        self::assertCount(1, $deleted);
        self::assertCount(1, $created);

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter(sprintf('form[name="delete_urlalias_%s"]', $aliasId))->form());
        self::assertResponseRedirects($url.'#manage-aliases');
        self::assertCount(1, $aliasDeleted);
        $this->em()->clear();
        self::assertNull($this->em()->find(UrlAlias::class, $aliasId));
        self::assertSame([], static::getContainer()->get(RedirectionRepository::class)->findByNode($source->getNode()));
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

    private function createRedirection(string $query, NodesSources $source): Redirection
    {
        $redirection = $this->redirections()->create(Actor::system(), new RedirectionInput(query: '/'.$query, redirectNodeSource: $source));
        $this->created[] = [Redirection::class, (int) $redirection->getId()];

        return $redirection;
    }

    private function createTranslation(): Translation
    {
        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $this->em()->getRepository(Translation::class)->findAll(),
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);
        $translation = (new Translation())->setName($this->prefix.'-'.uniqid())->setLocale($locale)->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    private function createSource(string $suffix, ?Node $parent = null): NodesSources
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);
        $source = static::getContainer()->get(NodeCreator::class)
            ->create(Actor::system(), new NodeCreationInput($nodeType, $translation, $parent, $this->prefix.' '.$suffix));
        $source->getNode()->setNodeName($this->prefix.'-'.$suffix);
        $this->em()->flush();
        if (null === $parent) {
            $this->created[] = [Node::class, (int) $source->getNode()->getId()];
        }

        return $source;
    }

    private function seo(): NodeSeoManager
    {
        return static::getContainer()->get(NodeSeoManager::class);
    }

    private function redirections(): RedirectionManager
    {
        return static::getContainer()->get(RedirectionManager::class);
    }
}
