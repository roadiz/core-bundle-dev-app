<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesPreUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use RZ\Roadiz\CoreBundle\NodeSource\VersionReverter;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * VersionReverter requires ROLE_ACCESS_VERSIONS, replays a version without touching the node-source, restores it
 * through NodesSourcesUpdater (its votes, events and a new version) and skips values that cannot be restored with
 * a warning. The back-office node-source page previews a version without writing anything and restores it through
 * the service.
 */
final class VersionReverterTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_VERSIONS'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'vr-'.substr(md5(uniqid('', true)), 0, 10);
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

    public function testCheckAndPreviewHaveNoEffect(): void
    {
        $source = $this->createEditedSource('preview');
        $versions = $this->versionCount($source);
        $events = self::collectEvents(NodesSourcesUpdatedEvent::class);
        $actor = $this->actor(self::ROLES, readOnly: true);

        $input = $this->reverter()->versionInput($actor, $source, 2);
        self::assertNotNull($input);
        self::assertSame($this->prefix.' preview', $input->values['title']);
        self::assertSame('first content', $input->values['content']);
        self::assertTrue($input->requiredOnSentFieldsOnly);
        $check = $this->reverter()->check($actor, $source, 2);
        self::assertTrue($check->isValid());
        $prefix = sprintf('nodes/%s/sources/%s/', $source->getNode()->getId(), $source->getTranslation()->getLocale());
        self::assertSame(['from' => 'second content', 'to' => 'first content'], $check->changes[$prefix.'content']);
        self::assertSame(['from' => $this->prefix.' second', 'to' => $this->prefix.' preview'], $check->changes[$prefix.'title']);
        try {
            $this->reverter()->revert($actor, $source, 2);
            self::fail('A read-only actor must not restore a version.');
        } catch (ReadOnlyActorException) {
        }
        $this->em()->flush();

        self::assertCount(0, $events);
        self::assertSame($versions, $this->versionCount($source));
        self::assertSame([$this->prefix.' second', 'second content'], $this->stored($source));
    }

    public function testVersionsAndBaseContentAreVoted(): void
    {
        $source = $this->createEditedSource('voted');
        try {
            $this->reverter()->check($this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), $source, 2);
            self::fail('Restoring a version requires ROLE_ACCESS_VERSIONS.');
        } catch (AccessDeniedException) {
        }

        // A user chrooted on the node edits its content but not its base fields (title).
        $chrooted = $this->actor(self::ROLES, chroot: $source->getNode());
        try {
            $this->reverter()->check($chrooted, $source, 2);
            self::fail('Restoring a base field requires EDIT_BASE_CONTENT.');
        } catch (AccessDeniedException) {
        }
        $this->updater()->update(Actor::system(), $source, new NodesSourcesInput(['title' => $this->prefix.' voted'], true));
        self::assertTrue($this->reverter()->check($chrooted, $source, 2)->isValid());
    }

    public function testRevertGoesThroughTheUpdaterAndCreatesAVersion(): void
    {
        $source = $this->createEditedSource('revert');
        $versions = $this->versionCount($source);
        $connection = $this->em()->getConnection();
        $seen = [];
        $pre = self::collectEvents(NodesSourcesPreUpdatedEvent::class);
        static::getContainer()->get('event_dispatcher')->addListener(
            NodesSourcesUpdatedEvent::class,
            function () use ($connection, &$seen): void {
                $seen[] = $connection->isTransactionActive();
            }
        );

        $this->reverter()->revert(Actor::system(), $source, 2);

        self::assertCount(1, $pre);
        self::assertSame([true], $seen);
        self::assertSame($versions + 1, $this->versionCount($source));
        self::assertSame([$this->prefix.' revert', 'first content'], $this->stored($source));
    }

    public function testMissingVersionAndUnrestorableValues(): void
    {
        $source = $this->createEditedSource('skipped');
        self::assertFalse($this->reverter()->check(Actor::system(), $source, 99)->isValid());
        self::assertNull($this->reverter()->versionInput(Actor::system(), $source, 99));
        try {
            $this->reverter()->revert(Actor::system(), $source, 99);
            self::fail('A missing version must not be restored.');
        } catch (ValidationFailedException) {
        }

        // A field removed from the node type since that version.
        $entry = $this->secondEntry($source);
        $entry->setData([...$entry->getData() ?? [], 'removedField' => 'lost']);
        $this->em()->flush();

        $check = $this->reverter()->check(Actor::system(), $source, 2);
        self::assertTrue($check->isValid());
        self::assertCount(1, $check->warnings);
        self::assertStringContainsString('removedField', $check->warnings[0]);
        $this->reverter()->revert(Actor::system(), $source, 2);
        self::assertSame([$this->prefix.' skipped', 'first content'], $this->stored($source));
    }

    public function testBackofficePreviewWritesNothingAndRevertGoesThroughService(): void
    {
        $source = $this->createEditedSource('page');
        $versions = $this->versionCount($source);
        $events = self::collectEvents(NodesSourcesUpdatedEvent::class);
        $this->login(self::ROLES);
        $url = sprintf('/rz-admin/nodes/edit/%s/source/%s', $source->getNode()->getId(), $source->getTranslation()->getId());

        $crawler = $this->client->request('GET', $url.'?version=2');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('first content', (string) $this->client->getResponse()->getContent());
        $this->em()->flush();
        self::assertSame([$this->prefix.' second', 'second content'], $this->stored($source));
        self::assertSame($versions, $this->versionCount($source));

        $this->client->request('GET', $url.'?version=99');
        self::assertResponseStatusCodeSame(404);

        $this->client->submit($crawler->filter('form[name="revertVersion"]')->form());
        self::assertResponseRedirects($url);
        self::assertCount(1, $events);
        self::assertSame([$this->prefix.' page', 'first content'], $this->stored($source));
        self::assertSame($versions + 1, $this->versionCount($source));
    }

    /**
     * A node-source created (version 1), given a content (version 2), then edited: title and content changed.
     */
    private function createEditedSource(string $suffix): NodesSources
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);
        $source = static::getContainer()->get(NodeCreator::class)->create(
            Actor::system(),
            new NodeCreationInput($nodeType, $translation, null, $this->prefix.' '.$suffix),
        );
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];
        $this->updater()->update(Actor::system(), $source, new NodesSourcesInput(['sub_title' => 'Sub-title', 'content' => 'first content'], true));
        $this->updater()->update(Actor::system(), $source, new NodesSourcesInput([
            'title' => $this->prefix.' second',
            'content' => 'second content',
        ], true));

        return $source;
    }

    /**
     * @return array{string|null, string|null} the stored title and content
     */
    private function stored(NodesSources $source): array
    {
        $this->em()->clear();
        $fresh = $this->em()->find(NodesSources::class, $source->getId());
        self::assertInstanceOf(NodesSources::class, $fresh);

        return [$fresh->getTitle(), $fresh->getContent()]; // @phpstan-ignore method.notFound
    }

    private function versionCount(NodesSources $source): int
    {
        return \count(static::getContainer()->get(UserLogEntryRepository::class)->getLogEntries($source));
    }

    private function secondEntry(NodesSources $source): UserLogEntry
    {
        $entries = static::getContainer()->get(UserLogEntryRepository::class)->getLogEntries($source);
        $entry = $entries[\count($entries) - 2] ?? null;
        self::assertInstanceOf(UserLogEntry::class, $entry);
        self::assertSame(2, $entry->getVersion());

        return $entry;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false, ?Node $chroot = null): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        if (null !== $chroot) {
            $user->setChroot($chroot);
        }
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

    private function reverter(): VersionReverter
    {
        return static::getContainer()->get(VersionReverter::class);
    }

    private function updater(): NodesSourcesUpdater
    {
        return static::getContainer()->get(NodesSourcesUpdater::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
