<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\ActorTrait;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Event\FilterSettingEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingUpdatedEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Setting\SettingGroupInput;
use RZ\Roadiz\CoreBundle\Setting\SettingInput;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use RZ\Roadiz\OpenId\Authentication\Provider\SettingsRoleStrategy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * SettingManager votes SettingVoter (and ATTACH on a new document value) for an explicit actor, checks without any
 * effect, validates typed values, dispatches setting events after the flush and purges caches after the commit.
 */
final class SettingManagerTest extends KernelTestCase
{
    use ActorTrait;
    use DoctrineTrait;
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
        $this->prefix = 'sm_'.strtr(substr(md5(uniqid('', true)), 0, 10), '0123456789', 'ghijklmnop');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach ([Setting::class, SettingGroup::class] as $class) {
            foreach ($em->getRepository($class)->findAll() as $entity) {
                if (str_starts_with($entity->getName(), $this->prefix)) {
                    $this->created[] = [$class, (int) $entity->getId()];
                }
            }
        }
        foreach ($this->created as [$class, $id]) {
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
        $setting = $this->createSetting();
        $group = $this->createGroup();
        $actor = $this->actor(['ROLE_BACKEND_USER']);
        foreach ([
            'create' => fn () => $this->manager()->checkCreate($actor, $this->input()),
            'update' => fn () => $this->manager()->checkUpdate($actor, $setting, SettingInput::fromSetting($setting)),
            'delete' => fn () => $this->manager()->checkDelete($actor, $setting),
            'create group' => fn () => $this->manager()->checkCreateGroup($actor, new SettingGroupInput($this->prefix.'_group')),
            'update group' => fn () => $this->manager()->checkUpdateGroup($actor, $group, SettingGroupInput::fromSettingGroup($group)),
            'delete group' => fn () => $this->manager()->checkDeleteGroup($actor, $group),
        ] as $label => $check) {
            try {
                $check();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $setting = $this->createSetting();
        $group = $this->createGroup();
        $actor = $this->actor(self::ROLES, readOnly: true);
        $events = [self::collectEvents(SettingCreatedEvent::class), self::collectEvents(SettingUpdatedEvent::class), self::collectEvents(SettingDeletedEvent::class)];
        $purges = self::collectEvents(CachePurgeRequestEvent::class);
        $input = SettingInput::fromSetting($setting);
        $input->value = 'changed';

        self::assertTrue($this->manager()->checkCreate($actor, $this->input('_new'))->isValid());
        self::assertSame(
            [sprintf('settings/%s/value', $setting->getId()) => ['from' => 'value', 'to' => 'changed']],
            $this->manager()->checkUpdate($actor, $setting, $input)->changes,
        );
        self::assertTrue($this->manager()->checkDelete($actor, $setting)->isValid());
        self::assertTrue($this->manager()->checkCreateGroup($actor, new SettingGroupInput($this->prefix.'_group_new'))->isValid());
        self::assertTrue($this->manager()->checkDeleteGroup($actor, $group)->isValid());
        foreach ([
            fn () => $this->manager()->create($actor, $this->input('_new')),
            fn () => $this->manager()->update($actor, $setting, $input),
            fn () => $this->manager()->delete($actor, $setting),
            fn () => $this->manager()->createGroup($actor, new SettingGroupInput($this->prefix.'_group_new')),
            fn () => $this->manager()->updateGroup($actor, $group, new SettingGroupInput($this->prefix.'_group_renamed')),
            fn () => $this->manager()->deleteGroup($actor, $group),
        ] as $i => $action) {
            try {
                $action();
                self::fail($i.': a read-only actor must not write.');
            } catch (ReadOnlyActorException) {
            }
        }

        self::assertSame([0, 0, 0], array_map(count(...), $events));
        self::assertCount(0, $purges);
        self::assertSame('value', $this->reload($setting)->getRawValue());
        self::assertNull($this->findSetting($this->prefix.'_new'));
        self::assertNotNull($this->em()->find(SettingGroup::class, $group->getId()));
    }

    public function testNormalizedNameMustBeUnique(): void
    {
        $setting = $this->createSetting();
        $actor = $this->actor(self::ROLES);

        // "Foo Bar" and "foo_bar" are the same setting name.
        $check = $this->manager()->checkCreate($actor, $this->input(name: strtoupper(str_replace('_', ' ', $setting->getName()))));
        self::assertSame('name', $check->violations[0]?->getPropertyPath());
        self::assertFalse($this->manager()->checkCreate($actor, $this->input(name: '  '))->isValid(), 'blank name');

        // Its own unchanged name is not a duplicate.
        $input = SettingInput::fromSetting($setting);
        $input->description = 'described';
        self::assertTrue($this->manager()->checkUpdate($actor, $setting, $input)->isValid());

        $group = $this->createGroup();
        self::assertFalse($this->manager()->checkCreateGroup($actor, new SettingGroupInput($group->getName()))->isValid());
        self::assertTrue($this->manager()->checkUpdateGroup($actor, $group, new SettingGroupInput($group->getName(), true))->isValid());
    }

    public function testInvalidValuesAreViolations(): void
    {
        $actor = $this->actor(self::ROLES);
        foreach ([
            'email' => [FieldType::EMAIL_T, 'not an email'],
            'integer' => [FieldType::INTEGER_T, '1.5'],
            'decimal' => [FieldType::DECIMAL_T, 'abc'],
            'date-time' => [FieldType::DATETIME_T, 'yesterday'],
            'json' => [FieldType::JSON_T, '{"a":'],
            'yaml' => [FieldType::YAML_T, "a: [b\n"],
            'enumeration' => [FieldType::ENUM_T, 'c'],
            'missing document' => [FieldType::DOCUMENTS_T, '999999999'],
        ] as $label => [$type, $value]) {
            $input = $this->input();
            $input->type = $type;
            $input->defaultValues = 'a, b';
            $input->value = $value;
            $check = $this->manager()->checkCreate($actor, $input);
            self::assertSame('value', $check->violations[0]?->getPropertyPath(), $label);
            if (FieldType::YAML_T === $type) {
                self::assertSame('yaml.is.not.valid.{{ error }}', $check->violations[0]->getMessageTemplate());
            }
            try {
                $this->manager()->create($actor, $input);
                self::fail($label.' must be refused.');
            } catch (ValidationFailedException) {
            }

            $input->value = match ($type) {
                FieldType::EMAIL_T => 'valid@test.test',
                FieldType::INTEGER_T => '-12',
                FieldType::DECIMAL_T => '1.5',
                FieldType::DATETIME_T => (new \DateTime())->format('c'),
                FieldType::JSON_T => '{"a":1}',
                FieldType::YAML_T => "a: [b]\n",
                FieldType::ENUM_T => 'b',
                default => null,
            };
            self::assertTrue($this->manager()->checkCreate($actor, $input)->isValid(), $label.' valid value');
        }
        $input = $this->input();
        $input->type = FieldType::MANY_TO_MANY_T;
        self::assertSame('type', $this->manager()->checkCreate($actor, $input)->violations[0]?->getPropertyPath());
        self::assertNull($this->findSetting($this->prefix));

        // A stored value is not checked again when it is not changed.
        $setting = $this->createSetting();
        $setting->setType(FieldType::EMAIL_T)->setValue('legacy value');
        $this->em()->flush();
        $input = SettingInput::fromSetting($setting);
        $input->description = 'described';
        self::assertTrue($this->manager()->checkUpdate($actor, $setting, $input)->isValid());
    }

    public function testNewDocumentValueMustBeAttachable(): void
    {
        $document = new Document();
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];
        $input = $this->input();
        $input->type = FieldType::DOCUMENTS_T;
        $input->value = $document->getId();

        // Same answer as for an unknown document.
        $unknown = clone $input;
        $unknown->value = 999999999;
        $answers = [];
        foreach ([$input, $unknown] as $refused) {
            $check = $this->manager()->checkCreate($this->actor(self::ROLES), $refused);
            self::assertCount(1, $check->violations);
            $answers[] = [$check->violations[0]?->getPropertyPath(), $check->violations[0]?->getMessage()];
        }
        self::assertSame('value', $answers[0][0]);
        self::assertSame($answers[1], $answers[0]);
        $setting = $this->manager()->create($this->actor([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']), $input);
        self::assertSame((string) $document->getId(), $setting->getRawValue());

        // An unchanged document is not voted again.
        $edit = SettingInput::fromSetting($setting);
        $edit->description = 'described';
        self::assertTrue($this->manager()->checkUpdate($this->actor(self::ROLES), $setting, $edit)->isValid());
    }

    /**
     * The value of this setting grants roles: only a superadmin creates, edits, renames, imports or deletes it.
     */
    public function testSettingGrantingRolesIsChangedBySuperadminOnly(): void
    {
        $name = SettingsRoleStrategy::SETTING_NAME;
        self::assertNull($this->findSetting($name), 'Not part of the fixtures.');
        $named = new SettingInput();
        $named->name = 'OpenID default roles';
        $named->value = 'ROLE_ACCESS_NODES';
        $other = $this->createSetting();
        $renamedTo = SettingInput::fromSetting($other);
        $renamedTo->name = $name;
        $json = json_encode([['name' => $name, 'value' => 'ROLE_ACCESS_NODES']], \JSON_THROW_ON_ERROR);

        $superadmin = $this->actor(['ROLE_SUPERADMIN']);
        self::assertTrue($this->manager()->checkUpdate($superadmin, $other, $renamedTo)->isValid());
        self::assertTrue($this->manager()->checkImport($superadmin, $json)->isValid());
        $setting = $this->manager()->create($superadmin, $named);
        $this->created[] = [Setting::class, (int) $setting->getId()];
        self::assertSame($name, $setting->getName());
        $edited = SettingInput::fromSetting($setting);
        $edited->value = 'ROLE_ACCESS_TAGS';
        $renamedFrom = SettingInput::fromSetting($setting);
        $renamedFrom->name = $this->prefix.'_renamed';
        self::assertTrue($this->manager()->checkUpdate($superadmin, $setting, $edited)->isValid());

        $actor = $this->actor(self::ROLES);
        foreach ([
            'create' => fn () => $this->manager()->checkCreate($actor, $named),
            'edit' => fn () => $this->manager()->checkUpdate($actor, $setting, $edited),
            'rename from' => fn () => $this->manager()->checkUpdate($actor, $setting, $renamedFrom),
            'rename to' => fn () => $this->manager()->checkUpdate($actor, $other, $renamedTo),
            'import' => fn () => $this->manager()->checkImport($actor, $json),
            'delete' => fn () => $this->manager()->checkDelete($actor, $setting),
        ] as $label => $check) {
            try {
                $check();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->manager()->delete($superadmin, $setting);
        self::assertNull($this->findSetting($name));
    }

    public function testEventsAfterFlushAndPurgeAfterCommit(): void
    {
        $actor = $this->actor(self::ROLES);
        $connection = $this->em()->getConnection();
        $seen = [];
        foreach ([SettingCreatedEvent::class, SettingUpdatedEvent::class, SettingDeletedEvent::class] as $class) {
            static::getContainer()->get('event_dispatcher')->addListener($class, function (FilterSettingEvent $event) use (&$seen, $connection, $class): void {
                $seen[] = [$class, $connection->isTransactionActive(), null !== $event->getSetting()->getId()];
            });
        }
        $purges = self::collectEvents(CachePurgeRequestEvent::class);
        $settings = static::getContainer()->get(Settings::class);

        $setting = static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $purges): Setting {
            $setting = $this->manager()->create($actor, $this->input());
            self::assertCount(0, $purges, 'Not before the commit.');

            return $setting;
        });
        self::assertCount(1, $purges);
        self::assertSame('value', $settings->get($setting->getName()), 'The settings bag is reloaded.');

        $input = SettingInput::fromSetting($setting);
        $input->value = 'updated';
        $this->manager()->update($actor, $setting, $input);
        self::assertSame('updated', $settings->get($setting->getName()));
        // Nothing changed: no event.
        $this->manager()->update($actor, $setting, $input);
        $this->manager()->delete($actor, $setting);

        self::assertSame([
            [SettingCreatedEvent::class, true, true],
            [SettingUpdatedEvent::class, true, true],
            [SettingDeletedEvent::class, true, true],
        ], $seen);
        self::assertCount(3, $purges);
        self::assertFalse($settings->has($this->prefix));
    }

    public function testDeleteGroupKeepsItsSettings(): void
    {
        $actor = $this->actor(self::ROLES);
        $group = $this->manager()->createGroup($actor, new SettingGroupInput($this->prefix.'_group'));
        $input = $this->input();
        $input->settingGroup = $group;
        $setting = $this->manager()->create($actor, $input);

        $renamed = $this->manager()->updateGroup($actor, $group, new SettingGroupInput($this->prefix.'_group_renamed', true));
        self::assertTrue($renamed->isInMenu());
        self::assertSame(['1 setting is kept without group.'], $this->manager()->checkDeleteGroup($actor, $group)->warnings);
        $id = $group->getId();
        $this->manager()->deleteGroup($actor, $group);

        $this->em()->clear();
        self::assertNull($this->em()->find(SettingGroup::class, $id));
        self::assertNull($this->reload($setting)->getSettingGroup());
    }

    /**
     * Loaded settings of a deleted group lose it, as the foreign key does: a later flush in the same transaction (an
     * outer run) must not re-insert the group through them.
     */
    public function testDeletedGroupIsNotReinsertedByItsLoadedSettings(): void
    {
        $actor = $this->actor(self::ROLES);
        $group = $this->createGroup();
        $input = $this->input();
        $input->settingGroup = $group;
        $setting = $this->manager()->create($actor, $input);
        $name = $group->getName();

        static::getContainer()->get(TransactionRunner::class)->run(fn () => $this->manager()->deleteGroup($actor, $group));

        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM settings_groups WHERE name = ?', [$name]));
        self::assertNull($this->reload($setting)->getSettingGroup());
    }

    /**
     * A secret value is stored and read by the settings bag, but check results report its change without values.
     */
    public function testSecretValueChangesAreReportedWithoutValues(): void
    {
        $actor = $this->actor(self::ROLES);
        $input = $this->input();
        $input->secret = true;
        $setting = $this->manager()->create($actor, $input);
        $key = sprintf('settings/%s/value', $setting->getId());

        $input = SettingInput::fromSetting($setting);
        $input->value = 'changed';
        self::assertSame([$key => ['from' => null, 'to' => null]], $this->manager()->checkUpdate($actor, $setting, $input)->changes);

        // Revealing a secret with a new value does not report it either.
        $input->secret = false;
        $revealed = [sprintf('settings/%s/secret', $setting->getId()) => ['from' => true, 'to' => false], $key => ['from' => null, 'to' => null]];
        self::assertSame($revealed, $this->manager()->checkUpdate($actor, $setting, $input)->changes);

        $input->secret = true;
        $this->manager()->update($actor, $setting, $input);
        self::assertTrue($this->reload($setting)->isSecret());
        self::assertSame('changed', $this->reload($setting)->getRawValue());
        self::assertSame('changed', static::getContainer()->get(Settings::class)->get($setting->getName()));

        // Secret values are write-only: revealing a secret without a new value clears it.
        $setting = $this->reload($setting);
        $input = SettingInput::fromSetting($setting);
        $input->secret = false;
        self::assertSame($revealed, $this->manager()->checkUpdate($actor, $setting, $input)->changes);
        $this->manager()->update($actor, $setting, $input);
        self::assertFalse($this->reload($setting)->isSecret());
        self::assertNull($this->reload($setting)->getRawValue());
    }

    /**
     * A check never tells anything about a stored secret value: it is never validated against a new type (cleared
     * instead), and a given value is always validated and reported, equal to the stored one or not.
     */
    public function testStoredSecretValueIsNeverValidated(): void
    {
        $actor = $this->actor(self::ROLES);
        $input = $this->input();
        $input->secret = true;
        $input->value = 's3cr3t';
        $setting = $this->manager()->create($actor, $input);
        $key = sprintf('settings/%s/value', $setting->getId());

        $results = [];
        foreach ([[FieldType::ENUM_T, 's3cr3t, x'], [FieldType::ENUM_T, 'x, y'], [FieldType::INTEGER_T, null], [FieldType::EMAIL_T, null], [FieldType::JSON_T, null], [FieldType::DOCUMENTS_T, null]] as [$type, $choices]) {
            $input = SettingInput::fromSetting($setting);
            $input->type = $type;
            $input->defaultValues = $choices;
            $result = $this->manager()->checkUpdate($actor, $setting, $input);
            $results[] = [$result->violations->count(), $result->changes[$key] ?? null];
        }
        self::assertSame(array_fill(0, 6, [0, ['from' => null, 'to' => null]]), $results);

        // A given value is validated whether it equals the stored one or not.
        foreach (['s3cr3t', 'other'] as $value) {
            $input = SettingInput::fromSetting($setting);
            $input->type = FieldType::EMAIL_T;
            $input->value = $value;
            $input->valueGiven = true;
            self::assertSame(['value'], array_map(fn ($violation) => $violation->getPropertyPath(), iterator_to_array($this->manager()->checkUpdate($actor, $setting, $input)->violations)));
        }
        $input = SettingInput::fromSetting($setting);
        $input->valueGiven = true;
        self::assertSame([$key => ['from' => null, 'to' => null]], $this->manager()->checkUpdate($actor, $setting, $input)->changes);

        // Revealed with a given value, even the stored one: kept.
        $input->secret = false;
        $this->manager()->update($actor, $setting, $input);
        self::assertSame('s3cr3t', $this->reload($setting)->getRawValue());

        // Another type without a given value: cleared.
        $setting = $this->reload($setting);
        $input = SettingInput::fromSetting($setting);
        $input->secret = true;
        $this->manager()->update($actor, $setting, $input);
        $setting = $this->reload($setting);
        $input = SettingInput::fromSetting($setting);
        $input->type = FieldType::INTEGER_T;
        $this->manager()->update($actor, $setting, $input);
        self::assertNull($this->reload($setting)->getRawValue());
    }

    private function input(string $suffix = '', ?string $name = null): SettingInput
    {
        return new SettingInput(name: $name ?? $this->prefix.$suffix, value: 'value');
    }

    private function createSetting(): Setting
    {
        return $this->manager()->create(Actor::system(), $this->input('_'.strtr(uniqid(), '0123456789', 'ghijklmnop')));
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

    private function reload(Setting $setting): Setting
    {
        $this->em()->clear();
        $stored = $this->em()->find(Setting::class, $setting->getId());
        self::assertNotNull($stored);

        return $stored;
    }

    private function manager(): SettingManager
    {
        return static::getContainer()->get(SettingManager::class);
    }
}
