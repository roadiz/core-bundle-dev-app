<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Translation\TranslationInput;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use RZ\Roadiz\SolrBundle\Message\SolrDeleteMessage;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * TranslationManager votes TranslationVoter for an explicit actor, checks without any effect, keeps exactly one
 * default translation, which can never be disabled nor deleted, counts what a deletion removes and purges the Solr
 * documents of a deleted locale after the commit. The translations:* commands go through it.
 */
final class TranslationManagerTest extends KernelTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_TRANSLATIONS'];

    private string $prefix;
    private int $defaultId;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->prefix = 'tm-'.substr(md5(uniqid('', true)), 0, 10);
        $this->defaultId = (int) $this->repository()->findDefaults()[0]->getId();
        $this->transport()->reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        $default = $em->find(Translation::class, $this->defaultId);
        if (null !== $default && !$default->isDefaultTranslation()) {
            $this->manager()->makeDefault(Actor::system(), $default);
        }
        foreach ($em->getRepository(Translation::class)->findAll() as $translation) {
            if (str_starts_with($translation->getName(), $this->prefix)) {
                $this->created[] = [Translation::class, (int) $translation->getId()];
            }
        }
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testActorWithoutRoleIsDenied(): void
    {
        $translation = $this->createTranslation();
        $actor = $this->actor(['ROLE_BACKEND_USER']);
        foreach ([
            'create' => fn () => $this->manager()->checkCreate($actor, $this->input()),
            'update' => fn () => $this->manager()->checkUpdate($actor, $translation, TranslationInput::fromTranslation($translation)),
            'make default' => fn () => $this->manager()->checkMakeDefault($actor, $translation),
            'delete' => fn () => $this->manager()->checkDelete($actor, $translation),
        ] as $label => $check) {
            try {
                $check();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
            }
        }
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $translation = $this->createTranslation();
        $actor = $this->actor(self::ROLES, readOnly: true);
        $input = TranslationInput::fromTranslation($translation);
        $input->name = $this->prefix.'-renamed';
        $updated = self::collectEvents(TranslationUpdatedEvent::class);

        self::assertTrue($this->manager()->checkCreate($actor, $this->input('-new'))->isValid());
        self::assertSame(
            ['from' => $translation->getName(), 'to' => $this->prefix.'-renamed'],
            $this->manager()->checkUpdate($actor, $translation, $input)->changes[sprintf('translations/%d/name', $translation->getId())],
        );
        self::assertSame(
            ['from' => false, 'to' => true],
            $this->manager()->checkMakeDefault($actor, $translation)->changes[sprintf('translations/%d/defaultTranslation', $translation->getId())],
        );
        self::assertTrue($this->manager()->checkDelete($actor, $translation)->isValid());
        foreach ([
            fn () => $this->manager()->create($actor, $this->input('-new')),
            fn () => $this->manager()->update($actor, $translation, $input),
            fn () => $this->manager()->makeDefault($actor, $translation),
            fn () => $this->manager()->delete($actor, $translation),
        ] as $i => $action) {
            try {
                $action();
                self::fail($i.': a read-only actor must not write.');
            } catch (ReadOnlyActorException) {
            }
        }

        self::assertCount(0, $updated);
        self::assertCount(0, $this->transport()->getSent());
        $stored = $this->reload($translation);
        self::assertSame($translation->getName(), $stored->getName());
        self::assertFalse($stored->isDefaultTranslation());
        self::assertSame($this->defaultId, $this->repository()->findDefaults()[0]->getId());
        self::assertNull($this->repository()->findOneBy(['name' => $this->prefix.'-new']));
    }

    public function testCreateAndUpdateDispatchEventsAfterTheFlush(): void
    {
        $actor = $this->actor(self::ROLES);
        $connection = $this->em()->getConnection();
        $seen = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        foreach ([TranslationCreatedEvent::class, TranslationUpdatedEvent::class] as $class) {
            $dispatcher->addListener($class, function (TranslationCreatedEvent|TranslationUpdatedEvent $event) use ($connection, &$seen): void {
                $seen[] = $connection->fetchOne('SELECT name FROM translations WHERE id = ?', [$event->getTranslation()->getId()]);
            });
        }

        $translation = $this->manager()->create($actor, $this->input());
        $input = TranslationInput::fromTranslation($translation);
        $input->name = $this->prefix.'-renamed';
        $this->manager()->update($actor, $translation, $input);
        // Nothing changed: no event.
        $this->manager()->update($actor, $translation, TranslationInput::fromTranslation($translation));

        self::assertSame([$this->prefix, $this->prefix.'-renamed'], $seen);
        self::assertFalse($translation->isDefaultTranslation());
    }

    public function testInvalidValuesAreViolations(): void
    {
        $actor = $this->actor(self::ROLES);
        $other = $this->createTranslation();
        $other->setOverrideLocale('tm-ov');
        $this->em()->flush();
        foreach ([
            'blank name' => ['name', ''],
            'used name' => ['name', $other->getName()],
            'used locale' => ['locale', $other->getLocale()],
            'unknown locale' => ['locale', 'xx_NOPE'],
            'used override' => ['overrideLocale', 'tm-ov'],
        ] as $label => [$field, $value]) {
            $input = $this->input('-'.$label);
            $input->{$field} = $value;
            $check = $this->manager()->checkCreate($actor, $input);
            self::assertFalse($check->isValid(), $label);
            self::assertSame($field, $check->violations[0]?->getPropertyPath(), $label);
            try {
                $this->manager()->create($actor, $input);
                self::fail($label.' must be refused.');
            } catch (ValidationFailedException) {
            }
        }

        // Its own unchanged values are not duplicates; two translations without override do not collide.
        $translation = $this->createTranslation();
        $input = TranslationInput::fromTranslation($translation);
        $input->overrideLocale = '';
        $input->name = $this->prefix.'-kept';
        self::assertTrue($this->manager()->checkUpdate($actor, $translation, $input)->isValid());
        $this->manager()->update($actor, $translation, $input);
        $translation = $this->reload($translation);
        self::assertNull($translation->getOverrideLocale());

        // A case-only rename may match the translation itself in a case-insensitive collation.
        $input = TranslationInput::fromTranslation($translation);
        $input->name = mb_strtoupper((string) $translation->getName());
        self::assertTrue($this->manager()->checkUpdate($actor, $translation, $input)->isValid());
    }

    public function testMakeDefaultKeepsOneDefaultTranslation(): void
    {
        $actor = $this->actor(self::ROLES);
        $translation = $this->createTranslation();
        $updated = self::collectEvents(TranslationUpdatedEvent::class);

        $this->manager()->makeDefault($actor, $translation);

        self::assertCount(1, $updated);
        $this->em()->clear();
        $defaults = $this->repository()->findDefaults();
        self::assertCount(1, $defaults);
        self::assertSame($translation->getId(), $defaults[0]->getId());
        self::assertFalse($this->em()->find(Translation::class, $this->defaultId)?->isDefaultTranslation());
        // Already default: nothing changes.
        self::assertSame([], $this->manager()->checkMakeDefault($actor, $defaults[0])->changes);
    }

    public function testDefaultTranslationRules(): void
    {
        $actor = $this->actor(self::ROLES);
        $default = $this->em()->find(Translation::class, $this->defaultId);
        self::assertNotNull($default);

        $input = TranslationInput::fromTranslation($default);
        $input->available = false;
        $check = $this->manager()->checkUpdate($actor, $default, $input);
        self::assertSame('translation.%name%.default_cannot_be_disabled', $check->violations[0]?->getMessageTemplate());
        self::assertSame('available', $check->violations[0]?->getPropertyPath());

        self::assertSame(
            'translation.%name%.cannot_delete_default_translation',
            $this->manager()->checkDelete($actor, $default)->violations[0]?->getMessageTemplate(),
        );

        $unavailable = $this->createTranslation();
        $unavailable->setAvailable(false);
        $this->em()->flush();
        self::assertSame(
            'translation.%name%.unavailable_cannot_be_default',
            $this->manager()->checkMakeDefault($actor, $unavailable)->violations[0]?->getMessageTemplate(),
        );

        foreach ([
            fn () => $this->manager()->update($actor, $default, $input),
            fn () => $this->manager()->delete($actor, $default),
            fn () => $this->manager()->makeDefault($actor, $unavailable),
        ] as $i => $action) {
            try {
                $action();
                self::fail($i.' must be refused.');
            } catch (ValidationFailedException) {
            }
        }
        self::assertTrue($this->reload($default)->isAvailable());
        self::assertSame($this->defaultId, $this->repository()->findDefaults()[0]->getId());
    }

    public function testDeleteCountsWarningsCascadesAndPurgesSolrAfterTheCommit(): void
    {
        $actor = $this->actor(self::ROLES);
        $translation = $this->createTranslation();
        $nodeSource = $this->createNodeSource($translation);
        $tag = new Tag();
        $tag->setTagName($this->prefix.'-tag');
        $this->em()->persist($tag);
        $this->em()->persist(new TagTranslation($tag, $translation));
        $this->em()->flush();
        $this->created[] = [Tag::class, (int) $tag->getId()];
        $id = (int) $translation->getId();
        $nodeSourceId = $nodeSource->getId();

        $check = $this->manager()->checkDelete($actor, $translation);
        self::assertTrue($check->isValid());
        self::assertSame([
            '1 node-sources are deleted with this translation.',
            '1 tag translations are deleted with this translation.',
        ], $check->warnings);

        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            TranslationDeletedEvent::class,
            function (TranslationDeletedEvent $event) use ($connection, &$seen): void {
                $seen[] = [$event->getTranslation()->getId(), $connection->fetchOne('SELECT COUNT(*) FROM translations WHERE id = ?', [$event->getTranslation()->getId()])];
            }
        );
        $locale = $translation->getLocale();
        static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $translation): void {
            $this->manager()->delete($actor, $translation);
            self::assertSame([], $this->solrDeletes(), 'Not before the commit.');
        });

        self::assertSame([[$id, 1]], $seen, 'Dispatched before the removal, with the id.');
        self::assertSame([$locale], $this->solrDeletes());
        $this->em()->clear();
        self::assertNull($this->em()->find(Translation::class, $id));
        self::assertNull($this->em()->find(NodesSources::class, $nodeSourceId));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM tags_translations WHERE tag_id = ?', [$tag->getId()]));
    }

    public function testCommandsGoThroughTheManager(): void
    {
        $application = new Application(self::$kernel ?? self::fail());
        $created = self::collectEvents(TranslationCreatedEvent::class);
        $deleted = self::collectEvents(TranslationDeletedEvent::class);
        $defaultLocale = $this->em()->find(Translation::class, $this->defaultId)?->getLocale();

        $disable = new CommandTester($application->find('translations:disable'));
        self::assertSame(1, $disable->execute(['locale' => $defaultLocale], ['interactive' => false]));
        $delete = new CommandTester($application->find('translations:delete'));
        self::assertSame(1, $delete->execute(['locale' => $defaultLocale], ['interactive' => false]));
        self::assertTrue($this->reload($this->em()->find(Translation::class, $this->defaultId) ?? self::fail())->isAvailable());

        $locale = $this->unusedLocale();
        $create = new CommandTester($application->find('translations:create'));
        $create->setInputs(['yes']);
        self::assertSame(0, $create->execute(['name' => $this->prefix, 'locale' => $locale]));
        self::assertCount(1, $created);

        $disable->setInputs(['yes']);
        self::assertSame(0, $disable->execute(['locale' => $locale]));
        $this->em()->clear();
        self::assertFalse($this->repository()->findOneBy(['locale' => $locale])?->isAvailable());

        $delete->setInputs(['yes']);
        self::assertSame(0, $delete->execute(['locale' => $locale]));
        self::assertCount(1, $deleted);
        $this->em()->clear();
        self::assertNull($this->repository()->findOneBy(['locale' => $locale]));
    }

    /**
     * @return list<mixed> the locales of the sent Solr deletion messages
     */
    private function solrDeletes(): array
    {
        return array_values(array_map(
            fn (SolrDeleteMessage $message) => $message->getIdentifier(),
            array_filter(self::sentMessages(), fn (object $message) => $message instanceof SolrDeleteMessage && Translation::class === $message->getClassname()),
        ));
    }

    private function input(string $suffix = ''): TranslationInput
    {
        return new TranslationInput($this->prefix.$suffix, $this->unusedLocale());
    }

    private function createTranslation(): Translation
    {
        $translation = $this->manager()->create(Actor::system(), $this->input('-'.uniqid()));
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    private function createNodeSource(Translation $translation): NodesSources
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $nodeSource = static::getContainer()->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->created[] = [Node::class, (int) $nodeSource->getNode()->getId()];

        return $nodeSource;
    }

    private function unusedLocale(): string
    {
        $used = array_map(fn (Translation $translation): string => $translation->getLocale(), $this->repository()->findAll());
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);

        return $locale;
    }

    private function reload(Translation $translation): Translation
    {
        $this->em()->clear();
        $stored = $this->em()->find(Translation::class, $translation->getId());
        self::assertNotNull($stored);

        return $stored;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function repository(): TranslationRepository
    {
        return static::getContainer()->get(TranslationRepository::class);
    }

    private function manager(): TranslationManager
    {
        return static::getContainer()->get(TranslationManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
