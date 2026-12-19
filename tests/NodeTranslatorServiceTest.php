<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeTranslationInput;
use RZ\Roadiz\CoreBundle\Node\NodeTranslatorService;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Message\Handler\TranslateNodeMessageHandler;
use RZ\Roadiz\RozierBundle\Message\TranslateNodeMessage;
use RZ\Roadiz\RozierBundle\TranslateAssistant\Exception\TranslateAssistantUsageException;
use RZ\Roadiz\RozierBundle\TranslateAssistant\NodesSourcesTranslator;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantInput;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantInterface;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantOutput;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantUsage;
use RZ\Roadiz\SolrBundle\Message\SolrReindexMessage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * NodeTranslatorService votes TRANSLATE for an explicit actor, checks without writing anything, refuses an existing
 * translation unless descendants are translated too, and dispatches its events after the flush, inside the
 * transaction. The translate-assistant message handler votes again for the user who sent the message.
 */
final class NodeTranslatorServiceTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array TRANSLATE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'ntr-'.substr(md5(uniqid('', true)), 0, 10);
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
            if ($entity instanceof Node) {
                $entity->setParent(null);
            }
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCheckWritesNothing(): void
    {
        $other = $this->createTranslation();
        $node = $this->createNode('check');
        $created = self::collectEvents(NodesSourcesCreatedEvent::class);
        $count = $this->countSources();
        $messages = \count(self::sentMessages());

        $result = $this->service()->check($this->actor(readOnly: true), $node, new NodeTranslationInput($this->default(), $other));
        $this->em()->flush();

        self::assertTrue($result->isValid());
        self::assertSame([
            sprintf('nodes/%s/sources/%s', $node->getId(), $other->getLocale()) => ['from' => null, 'to' => $this->default()->getLocale()],
        ], $result->changes);
        self::assertSame([], $result->warnings);
        self::assertCount(0, $created);
        self::assertSame($count, $this->countSources());
        self::assertCount($messages, self::sentMessages());
    }

    public function testReadOnlyActorCanOnlyCheck(): void
    {
        $other = $this->createTranslation();
        $node = $this->createNode('read-only');
        try {
            $this->service()->translate($this->actor(readOnly: true), $node, new NodeTranslationInput(null, $other));
            self::fail('A read-only actor must not translate a node.');
        } catch (ReadOnlyActorException) {
        }
        self::assertNull($this->findSource($node, $other));
    }

    public function testActorMustBeGranted(): void
    {
        $other = $this->createTranslation();
        $chroot = $this->createNode('chroot');
        $inside = $this->createNode('inside', $chroot);

        foreach ([
            'no node role' => [$this->actor(['ROLE_BACKEND_USER']), $inside],
            'chroot itself' => [$this->actor(chroot: $chroot), $chroot],
        ] as $label => [$actor, $node]) {
            try {
                $this->service()->check($actor, $node, new NodeTranslationInput(null, $other));
                self::fail($label.': the translation must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        self::assertTrue($this->service()->check($this->actor(chroot: $chroot), $inside, new NodeTranslationInput(null, $other))->isValid());
    }

    public function testExistingTranslationIsRefusedUnlessOffspring(): void
    {
        $other = $this->createTranslation();
        $root = $this->createNode('root');
        $child = $this->createNode('child', $root);
        $this->service()->translate($this->actor(), $root, new NodeTranslationInput(null, $other));

        try {
            $this->service()->translate($this->actor(), $root, new NodeTranslationInput(null, $other));
            self::fail('An existing translation must be refused.');
        } catch (ValidationFailedException) {
        }
        self::assertNull($this->findSource($child, $other));
        $root = $this->em()->find(Node::class, $root->getId());
        $other = $this->em()->find(Translation::class, $other->getId());
        self::assertInstanceOf(Node::class, $root);
        self::assertInstanceOf(Translation::class, $other);

        // Resumed subtree: the root is skipped, its child is translated.
        $created = $this->service()->translate($this->actor(), $root, new NodeTranslationInput(null, $other, offspring: true));

        self::assertCount(1, $created);
        self::assertSame($child->getId(), $created[0]->getNode()->getId());
        self::assertNotNull($this->findSource($child, $other));
    }

    public function testWarnsAboutBaseTranslationFallback(): void
    {
        $other = $this->createTranslation();
        $missing = $this->createTranslation();
        $node = $this->createNode('fallback');
        $translator = static::getContainer()->get(TranslatorInterface::class);

        $result = $this->service()->check($this->actor(), $node, new NodeTranslationInput($missing, $other));

        self::assertTrue($result->isValid());
        self::assertSame([$translator->trans('node.%name%.translated.from.%locale%.instead.of.%from%', [
            '%name%' => $node->getNodeName(),
            '%locale%' => $this->default()->getLocale(),
            '%from%' => $missing->getLocale(),
        ])], $result->warnings);
    }

    public function testTranslateDispatchesEventsAfterFlushInsideTransaction(): void
    {
        $other = $this->createTranslation();
        $node = $this->createNode('events');
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodesSourcesCreatedEvent::class,
            function (NodesSourcesCreatedEvent $event) use ($connection, &$seen): void {
                $seen[] = [
                    $connection->isTransactionActive(),
                    (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_sources WHERE id = ?', [$event->getNodeSource()->getId()]),
                ];
            }
        );
        $updated = self::collectEvents(NodesSourcesUpdatedEvent::class);

        $created = $this->service()->translate(Actor::system(), $node, new NodeTranslationInput(null, $other));

        self::assertCount(1, $created);
        self::assertSame([[true, 1]], $seen);
        self::assertCount(1, $updated);
        self::assertContains(
            $created[0]->getId(),
            array_map(
                fn (SolrReindexMessage $message) => $message->getIdentifier(),
                array_filter(self::sentMessages(), fn (object $message) => $message instanceof SolrReindexMessage && NodesSources::class === $message->getClassname()),
            ),
        );
    }

    public function testHandlerTranslatesForMessageUserAndPassesItToChildren(): void
    {
        $other = $this->createTranslation();
        $root = $this->createNode('handler');
        $child = $this->createNode('handler-child', $root);
        $user = $this->createUser(self::TRANSLATE_ROLES);

        $this->handler()(new TranslateNodeMessage($root->getId(), $this->default()->getId(), $other->getId(), true, $user->getId()));

        $source = $this->findSource($root, $other);
        self::assertNotNull($source);
        self::assertSame('['.$this->prefix.'-handler]', $source->getTitle());
        $children = array_values(array_filter(self::sentMessages(), fn (object $message) => $message instanceof TranslateNodeMessage));
        self::assertCount(1, $children);
        self::assertSame($child->getId(), $children[0]->getNodeId());
        self::assertSame($user->getId(), $children[0]->getUserId());
    }

    public function testHandlerRefusesWithoutRetryWhenUserMayNotTranslate(): void
    {
        $other = $this->createTranslation();
        $node = $this->createNode('handler-refused');
        $disabled = $this->createUser(self::TRANSLATE_ROLES, enabled: false);

        foreach ([
            'no user' => null,
            'unknown user' => \PHP_INT_MAX,
            'disabled user' => $disabled->getId(),
            'no node role' => $this->createUser(['ROLE_BACKEND_USER'])->getId(),
        ] as $label => $userId) {
            try {
                $this->handler()(new TranslateNodeMessage($node->getId(), $this->default()->getId(), $other->getId(), false, $userId));
                self::fail($label.': the message must be refused.');
            } catch (UnrecoverableMessageHandlingException) {
            }
            if (!$this->em()->isOpen()) {
                static::getContainer()->get('doctrine')->resetManager();
            }
        }
        self::assertNull($this->findSource($node, $other));
    }

    public function testHandlerAttributesVersionsAndLogsToTheMessageUserAndRestoresTheToken(): void
    {
        $other = $this->createTranslation();
        $node = $this->createNode('handler-author');
        $user = $this->createUser(self::TRANSLATE_ROLES);
        $tokenStorage = static::getContainer()->get(TokenStorageInterface::class);
        $tokenStorage->setToken(null);
        // The translation log is written with the token of this moment (DoctrineHandler).
        $authors = [];
        static::getContainer()->get('event_dispatcher')->addListener(NodesSourcesCreatedEvent::class, function () use ($tokenStorage, &$authors): void {
            $authors[] = $tokenStorage->getToken()?->getUserIdentifier();
        });

        $this->handler()(new TranslateNodeMessage($node->getId(), $this->default()->getId(), $other->getId(), false, $user->getId()));

        self::assertSame([$user->getUserIdentifier()], $authors);
        self::assertNull($tokenStorage->getToken(), 'The token never leaks to the next message.');
        $source = $this->findSource($node, $other);
        self::assertNotNull($source);
        $version = $this->em()->getRepository(UserLogEntry::class)->findOneBy([
            'objectClass' => $this->em()->getClassMetadata($source::class)->getName(),
            'objectId' => (string) $source->getId(),
        ]);
        self::assertInstanceOf(UserLogEntry::class, $version);
        self::assertSame($user->getUserIdentifier(), $version->getUsername());

        // A failing message restores the previous token too.
        $previous = new UsernamePasswordToken($this->createUser(self::TRANSLATE_ROLES), 'main', []);
        $tokenStorage->setToken($previous);
        try {
            $this->handler(failing: true)(new TranslateNodeMessage($this->createNode('handler-author-failing')->getId(), $this->default()->getId(), $other->getId(), false, $user->getId()));
            self::fail('A quota failure must not be retried.');
        } catch (UnrecoverableMessageHandlingException) {
        }
        self::assertSame($previous, $tokenStorage->getToken());
        $tokenStorage->setToken(null);
    }

    public function testHandlerLogsAssistantFailureAfterRollback(): void
    {
        $other = $this->createTranslation();
        $node = $this->createNode('handler-quota');
        $user = $this->createUser(self::TRANSLATE_ROLES);
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $warning = static::getContainer()->get(TranslatorInterface::class)->trans('translate_assistant.error.quota_exceeded', ['%name%' => $node->getNodeName()]);

        try {
            $this->handler(failing: true)(new TranslateNodeMessage($node->getId(), $this->default()->getId(), $other->getId(), false, $user->getId()));
            self::fail('A quota failure must not be retried.');
        } catch (UnrecoverableMessageHandlingException $exception) {
            self::assertInstanceOf(TranslateAssistantUsageException::class, $exception->getPrevious());
        }

        // The rolled-back transaction closed the entity manager: it is reset so that the warning reaches the log table.
        self::assertTrue($this->em()->isOpen());
        self::assertTrue($handler->hasErrorThatContains($warning));
        self::assertNull($this->findSource($node, $other));
    }

    public function testBackofficeTranslatesThroughService(): void
    {
        $other = $this->createTranslation();
        $node = $this->createNode('backoffice');
        $created = self::collectEvents(NodesSourcesCreatedEvent::class);
        $this->client->loginUser($this->createUser(self::TRANSLATE_ROLES), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/nodes/translate/'.$node->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name=translate_node]')->form([
            'translate_node[sourceTranslation]' => (string) $this->default()->getId(),
            'translate_node[translation]' => (string) $other->getId(),
        ]));

        self::assertResponseRedirects();
        self::assertCount(1, $created);
        self::assertNotNull($this->findSource($node, $other));
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles = self::TRANSLATE_ROLES, bool $readOnly = false, ?Node $chroot = null): Actor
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
    private function createUser(array $roles, bool $enabled = true): User
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled($enabled);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function createTranslation(): Translation
    {
        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $this->em()->getRepository(Translation::class)->findAll(),
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);
        $translation = (new Translation())->setName($this->prefix.'-'.$locale)->setLocale($locale)->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    private function createNode(string $suffix, ?Node $parent = null): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);

        if (null !== $parent) {
            $parent = $this->em()->find(Node::class, $parent->getId());
        }
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $this->default(),
            parent: $parent,
        );
        $source->getNode()->setNodeName($this->prefix.'-'.$suffix);
        $source->setTitle($this->prefix.'-'.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source->getNode();
    }

    private function default(): Translation
    {
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function findSource(Node $node, Translation $translation): ?NodesSources
    {
        $this->em()->clear();
        $node = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $node);

        return static::getContainer()->get(AllStatusesNodesSourcesRepository::class)->findOneByNodeAndTranslation($node, $translation);
    }

    private function countSources(): int
    {
        return $this->em()->getRepository(NodesSources::class)->count([]);
    }

    private function handler(bool $failing = false): TranslateNodeMessageHandler
    {
        $container = static::getContainer();
        $assistant = $this->assistant($failing);

        return new TranslateNodeMessageHandler(
            $this->service(),
            new NodesSourcesTranslator($assistant),
            $assistant,
            $container->get(AllStatusesNodeRepository::class),
            $container->get(AllStatusesNodesSourcesRepository::class),
            $container->get('doctrine'),
            $container->get(NodeTypes::class),
            $container->get(MessageBusInterface::class),
            $container->get(LogTrail::class),
            $container->get(TranslatorInterface::class),
            $container->get(TokenStorageInterface::class),
        );
    }

    private function assistant(bool $failing): TranslateAssistantInterface
    {
        return new class($failing) implements TranslateAssistantInterface {
            public function __construct(private readonly bool $failing)
            {
            }

            #[\Override]
            public function translate(TranslateAssistantInput $translatorDto): TranslateAssistantOutput
            {
                if ($this->failing) {
                    throw new TranslateAssistantUsageException('Quota exceeded.');
                }

                return new TranslateAssistantOutput(
                    originalText: $translatorDto->text,
                    translatedText: '['.$translatorDto->text.']',
                    sourceLang: $translatorDto->sourceLang ?? '',
                    targetLang: $translatorDto->targetLang,
                );
            }

            #[\Override]
            public function rephrase(TranslateAssistantInput $translatorDto): TranslateAssistantOutput
            {
                throw new \LogicException('Not used.');
            }

            #[\Override]
            public function supportRephrase(): bool
            {
                return false;
            }

            #[\Override]
            public function usage(): ?TranslateAssistantUsage
            {
                return null;
            }
        };
    }

    private function service(): NodeTranslatorService
    {
        return static::getContainer()->get(NodeTranslatorService::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
