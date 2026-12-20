<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Event\FilterSettingEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingUpdatedEvent;
use RZ\Roadiz\CoreBundle\Importer\SettingsImporter;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Setting\SettingGroupInput;
use RZ\Roadiz\CoreBundle\Setting\SettingInput;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Settings imports go through SettingManager: every setting is checked and voted first, then all are saved in one
 * transaction, or none; events are dispatched after the flush and caches purged once after the commit. Exports are
 * read back by imports.
 */
final class SettingImportTest extends KernelTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_SETTINGS'];

    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        // Setting names only keep lowercase letters.
        $this->prefix = 'si_'.strtr(substr(md5(uniqid('', true)), 0, 10), '0123456789', 'ghijklmnop');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        $created = [];
        foreach ([Setting::class, SettingGroup::class] as $class) {
            foreach ($em->getRepository($class)->findAll() as $entity) {
                if (str_starts_with(strtolower($entity->getName()), $this->prefix)) {
                    $created[] = [$class, (int) $entity->getId()];
                }
            }
        }
        foreach ([...$created, ...$this->created] as [$class, $id]) {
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
        $actor = $this->actor(['ROLE_BACKEND_USER']);
        foreach ([
            'check import' => fn () => $this->manager()->checkImport($actor, '[]'),
            'import' => fn () => $this->manager()->import($actor, '[]'),
            'export' => fn () => $this->manager()->export($actor),
            'export group' => fn () => $this->manager()->export($actor, $this->createGroup()),
        ] as $label => $call) {
            try {
                $call();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $actor = $this->actor(self::ROLES, readOnly: true);
        $events = [self::collectEvents(SettingCreatedEvent::class), self::collectEvents(SettingUpdatedEvent::class)];
        $purges = self::collectEvents(CachePurgeRequestEvent::class);
        $json = $this->json([['name' => $this->prefix.'_new', 'value' => 'v', 'settingGroup' => ['name' => $this->prefix.'_group']]]);

        $check = $this->manager()->checkImport($actor, $json);
        self::assertTrue($check->isValid());
        self::assertSame(['from' => null, 'to' => $this->prefix.'_new'], $check->changes['settings/new-0/name']);
        self::assertSame(['from' => null, 'to' => $this->prefix.'_group'], $check->changes['setting_groups/new-0/name']);
        try {
            $this->manager()->import($actor, $json);
            self::fail('A read-only actor must not import.');
        } catch (ReadOnlyActorException) {
        }

        self::assertSame([0, 0], array_map(count(...), $events));
        self::assertCount(0, $purges);
        self::assertNull($this->findSetting($this->prefix.'_new'));
        self::assertNull($this->findGroup($this->prefix.'_group'));
    }

    /**
     * One invalid setting among valid ones: nothing is created nor changed, no event, no purge.
     */
    public function testInvalidImportHasNoPartialEffect(): void
    {
        $existing = $this->createSetting('kept');
        $actor = $this->actor(self::ROLES);
        $events = [self::collectEvents(SettingCreatedEvent::class), self::collectEvents(SettingUpdatedEvent::class)];
        $purges = self::collectEvents(CachePurgeRequestEvent::class);
        $json = $this->json([
            ['name' => $this->prefix.'_valid', 'value' => 'v', 'settingGroup' => ['name' => $this->prefix.'_group']],
            ['name' => $existing->getName(), 'value' => 'changed', 'description' => 'changed'],
            ['name' => $this->prefix.'_email', 'type' => FieldType::EMAIL_T->value, 'value' => 'not an email'],
        ]);

        $check = $this->manager()->checkImport($actor, $json);
        self::assertSame(['[2][value]'], $this->paths($check->violations));
        try {
            $this->manager()->import($actor, $json);
            self::fail('An invalid import must be refused.');
        } catch (ValidationFailedException $exception) {
            self::assertNull($exception->getValue(), 'The file, which holds values, is not attached.');
        }

        self::assertSame([0, 0], array_map(count(...), $events));
        self::assertCount(0, $purges);
        self::assertNull($this->findSetting($this->prefix.'_valid'));
        self::assertNull($this->findGroup($this->prefix.'_group'));
        $stored = $this->findSetting($existing->getName());
        self::assertSame('kept', $stored?->getRawValue());
        self::assertNull($stored?->getDescription());
    }

    public function testMalformedFilesAreViolations(): void
    {
        $actor = $this->actor(self::ROLES);
        foreach ([
            'not json' => ['{"a":', ''],
            'empty' => ['', ''],
            'null' => ['null', ''],
            'object' => ['{"name":"x"}', ''],
            'no name' => [$this->json([['value' => 'v']]), '[0][name]'],
            'unknown type' => [$this->json([['name' => 'x', 'type' => FieldType::MANY_TO_MANY_T->value]]), '[0][type]'],
            'array value' => [$this->json([['name' => 'x', 'value' => ['a']]]), '[0][value]'],
            'group without name' => [$this->json([['name' => 'x', 'settingGroup' => ['inMenu' => true]]]), '[0][settingGroup][name]'],
            'duplicate name' => [$this->json([['name' => $this->prefix.' A'], ['name' => strtoupper($this->prefix).'_a']]), '[1][name]'],
        ] as $label => [$json, $path]) {
            $violations = $this->manager()->checkImport($actor, $json)->violations;
            self::assertGreaterThan(0, $violations->count(), $label);
            self::assertSame($path, $violations[0]?->getPropertyPath(), $label);
        }
    }

    public function testValidImportCreatesAndUpdatesWithEventsAndOnePurge(): void
    {
        $group = $this->createGroup();
        $kept = $this->createSetting('kept value');
        $changed = $this->createSetting('old value');
        $same = $this->createSetting('same');
        $actor = $this->actor(self::ROLES);
        $connection = $this->em()->getConnection();
        $seen = [];
        foreach ([SettingCreatedEvent::class, SettingUpdatedEvent::class] as $class) {
            static::getContainer()->get('event_dispatcher')->addListener($class, function (FilterSettingEvent $event) use (&$seen, $connection, $class): void {
                $seen[] = [$class, $event->getSetting()->getName(), $connection->isTransactionActive(), null !== $event->getSetting()->getId()];
            });
        }
        $purges = self::collectEvents(CachePurgeRequestEvent::class);

        $settings = $this->manager()->import($actor, $this->json([
            ['name' => $this->prefix.'_new', 'type' => FieldType::INTEGER_T->value, 'value' => 12, 'settingGroup' => ['name' => $group->getName(), 'inMenu' => true]],
            // No value: the stored value is kept.
            ['name' => $kept->getName(), 'description' => 'described', 'visible' => false],
            // A file value only initializes new settings: the stored value is kept.
            ['name' => $changed->getName(), 'value' => 'new value', 'settingGroup' => ['name' => $this->prefix.'_other_group']],
            // Unchanged: no event.
            ['name' => $same->getName(), 'value' => 'same'],
        ]));

        self::assertCount(4, $settings);
        self::assertSame([
            [SettingCreatedEvent::class, $this->prefix.'_new', true, true],
            [SettingUpdatedEvent::class, $kept->getName(), true, true],
            [SettingUpdatedEvent::class, $changed->getName(), true, true],
        ], $seen);
        self::assertCount(1, $purges, 'Caches are purged once, after the commit.');

        $new = $this->findSetting($this->prefix.'_new');
        self::assertSame('12', $new?->getRawValue());
        self::assertSame(FieldType::INTEGER_T, $new?->getType());
        self::assertSame($group->getId(), $new?->getSettingGroup()?->getId());
        self::assertTrue($this->findGroup($group->getName())?->isInMenu());
        $stored = $this->findSetting($kept->getName());
        self::assertSame('kept value', $stored?->getRawValue());
        self::assertSame('described', $stored?->getDescription());
        self::assertFalse($stored?->isVisible());
        $stored = $this->findSetting($changed->getName());
        self::assertSame('old value', $stored?->getRawValue());
        self::assertSame($this->prefix.'_other_group', $stored?->getSettingGroup()?->getName());

        // Group names equal for the database unique index are one group.
        $this->manager()->import($actor, $this->json([
            ['name' => $this->prefix.'_accented', 'settingGroup' => ['name' => $this->prefix.'_Médias']],
            ['name' => $this->prefix.'_plain', 'settingGroup' => ['name' => $this->prefix.'_medias ']],
        ]));
        self::assertSame(
            $this->findSetting($this->prefix.'_accented')?->getSettingGroup()?->getId(),
            $this->findSetting($this->prefix.'_plain')?->getSettingGroup()?->getId(),
        );
    }

    public function testDocumentValueMustExistAndBeAttachable(): void
    {
        $document = new Document();
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];
        $entry = ['name' => $this->prefix.'_document', 'type' => FieldType::DOCUMENTS_T->value];

        $check = $this->manager()->checkImport($this->actor(self::ROLES), $this->json([[...$entry, 'value' => 999999999]]));
        self::assertSame(['[0][value]'], $this->paths($check->violations));
        try {
            $this->manager()->checkImport($this->actor(self::ROLES), $this->json([[...$entry, 'value' => $document->getId()]]));
            self::fail('Importing a document value without the documents role must be denied.');
        } catch (AccessDeniedException) {
        }
        self::assertNull($this->findSetting($this->prefix.'_document'));

        $this->manager()->import($this->actor([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']), $this->json([[...$entry, 'value' => $document->getId()]]));
        self::assertSame((string) $document->getId(), $this->findSetting($this->prefix.'_document')?->getRawValue());
    }

    /**
     * The installation commands import as the system actor, without any security token.
     */
    public function testImporterImportsAsSystemActor(): void
    {
        $importer = static::getContainer()->get(SettingsImporter::class);
        self::assertTrue($importer->import($this->json([['name' => $this->prefix.'_system', 'value' => 'v']])));
        self::assertSame('v', $this->findSetting($this->prefix.'_system')?->getRawValue());

        try {
            $importer->import($this->json([['name' => $this->prefix.'_invalid', 'type' => FieldType::EMAIL_T->value, 'value' => 'x']]));
            self::fail('An invalid file must be refused.');
        } catch (ValidationFailedException) {
        }
        self::assertNull($this->findSetting($this->prefix.'_invalid'));

        // The settings installed by the install command are valid.
        $fixtures = (string) file_get_contents(dirname(__DIR__).'/lib/RoadizCoreBundle/config/fixtures/settings.json');
        self::assertTrue($this->manager()->checkImport(Actor::system(), $fixtures)->isValid());
    }

    public function testExportIsReadBackByImport(): void
    {
        $actor = $this->actor(self::ROLES);
        $group = $this->manager()->createGroup($actor, new SettingGroupInput($this->prefix.'_group', true));
        foreach ([
            new SettingInput($this->prefix.'_a', 'A', true, FieldType::STRING_T, $group, null, 'value a'),
            new SettingInput($this->prefix.'_b', null, false, FieldType::ENUM_T, $group, 'x, y', 'y'),
        ] as $input) {
            $this->manager()->create($actor, $input);
        }
        $export = $this->manager()->export($actor, $group);

        // The format is unchanged: values are not exported.
        self::assertSame([
            ['name' => $this->prefix.'_a', 'description' => 'A', 'visible' => true, 'secret' => false, 'settingGroup' => ['inMenu' => true, 'name' => $this->prefix.'_group'], 'type' => FieldType::STRING_T->value, 'defaultValues' => null],
            ['name' => $this->prefix.'_b', 'description' => null, 'visible' => false, 'secret' => false, 'settingGroup' => ['inMenu' => true, 'name' => $this->prefix.'_group'], 'type' => FieldType::ENUM_T->value, 'defaultValues' => 'x, y'],
        ], json_decode($export, true));
        self::assertSame([], $this->manager()->checkImport($actor, $export)->changes, 'An export imports without change.');

        // Changed settings are restored from the export, their values kept.
        $a = $this->findSetting($this->prefix.'_a') ?? self::fail();
        $this->manager()->update($actor, $a, new SettingInput($a->getName(), 'changed', false, FieldType::TEXT_T, null, null, 'value a'));
        $this->em()->clear();
        $group = $this->findGroup($this->prefix.'_group') ?? self::fail();
        $this->manager()->updateGroup($actor, $group, new SettingGroupInput($group->getName(), false));
        $this->manager()->import($actor, $export);

        self::assertSame($export, $this->manager()->export($actor, $this->findGroup($this->prefix.'_group')));
        self::assertSame('value a', $this->findSetting($this->prefix.'_a')?->getRawValue());
        self::assertSame('y', $this->findSetting($this->prefix.'_b')?->getRawValue());
    }

    /**
     * A secret value is never exported, and an import without value keeps it: on a new setting, the file value only
     * initializes it.
     */
    public function testSecretSettingIsExportedWithoutValueAndKeptOnImport(): void
    {
        $actor = $this->actor(self::ROLES);
        $group = $this->manager()->createGroup($actor, new SettingGroupInput($this->prefix.'_group'));
        $this->manager()->create($actor, new SettingInput(name: $this->prefix.'_secret', settingGroup: $group, value: 's3cr3t', secret: true));

        $export = $this->manager()->export($actor, $group);
        self::assertStringNotContainsString('s3cr3t', $export);
        $entry = json_decode($export, true)[0];
        self::assertTrue($entry['secret']);
        self::assertArrayNotHasKey('value', $entry);

        // The export is read back, the value kept; a secret value only initializes a new setting.
        self::assertSame([], $this->manager()->checkImport($actor, $export)->changes);
        $this->manager()->import($actor, $this->json([
            ['name' => $this->prefix.'_secret', 'secret' => true],
            ['name' => $this->prefix.'_new_secret', 'secret' => true, 'value' => 'initial'],
        ]));
        self::assertSame('s3cr3t', $this->findSetting($this->prefix.'_secret')?->getRawValue());
        $new = $this->findSetting($this->prefix.'_new_secret');
        self::assertTrue($new?->isSecret());
        self::assertSame('initial', $new?->getRawValue());

        // A missing secret flag keeps the stored one.
        $this->manager()->import($actor, $this->json([['name' => $this->prefix.'_secret', 'description' => 'changed']]));
        self::assertTrue($this->findSetting($this->prefix.'_secret')?->isSecret());

        // Secret values are write-only: an import making a secret setting non-secret clears its value, file value or not.
        $json = $this->json([['name' => $this->prefix.'_secret', 'secret' => false, 'value' => 's3cr3t']]);
        $key = sprintf('settings/%s/value', $this->findSetting($this->prefix.'_secret')?->getId());
        self::assertSame(['from' => null, 'to' => null], $this->manager()->checkImport($actor, $json)->changes[$key] ?? null);
        $this->manager()->import($actor, $json);
        $revealed = $this->findSetting($this->prefix.'_secret');
        self::assertFalse($revealed?->isSecret());
        self::assertNull($revealed?->getRawValue());
    }

    /**
     * @param array<mixed> $data
     */
    private function json(array $data): string
    {
        return json_encode($data, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param iterable<\Symfony\Component\Validator\ConstraintViolationInterface> $violations
     *
     * @return list<string>
     */
    private function paths(iterable $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    private function createSetting(string $value): Setting
    {
        return $this->manager()->create(Actor::system(), new SettingInput(name: $this->prefix.'_'.strtr(uniqid(), '0123456789', 'ghijklmnop'), value: $value));
    }

    private function createGroup(): SettingGroup
    {
        return $this->manager()->createGroup(Actor::system(), new SettingGroupInput($this->prefix.'_group_'.uniqid()));
    }

    private function findSetting(string $name): ?Setting
    {
        $this->em()->clear();

        return $this->em()->getRepository(Setting::class)->findOneBy(['name' => $name]);
    }

    private function findGroup(string $name): ?SettingGroup
    {
        $this->em()->clear();

        return $this->em()->getRepository(SettingGroup::class)->findOneBy(['name' => $name]);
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

    private function manager(): SettingManager
    {
        return static::getContainer()->get(SettingManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
