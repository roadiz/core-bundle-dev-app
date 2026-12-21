<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Setting;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\ImportViolation;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingUpdatedEvent;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Repository\SettingGroupRepository;
use RZ\Roadiz\CoreBundle\Repository\SettingRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\SettingVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, updates and deletes settings and setting groups on behalf of an actor.
 *
 * Votes SettingVoter (CREATE on the new setting or group, EDIT on the setting or group before and after the change,
 * DELETE), READ on a newly set setting group, and DocumentVoter::ATTACH on a newly set document value. Values are
 * validated on a detached copy (entity constraints, a type among Setting::$availableTypes, and a new value matching
 * its type: email, integer, decimal, date-time, JSON, YAML, one of the default values of an enumeration, an existing
 * document). Setting values are never logged, and the value of a secret setting (before or after the change) is
 * reported as a change without its values. Secret values are write-only, and a check never tells anything about a
 * stored one: it is never validated, a value given to a secret setting (SettingInput::$valueGiven, or a value other
 * than the stored one) is always validated and reported as a change, and a secret setting made non-secret or given
 * another type loses its value, unless the same change gives one (update and import alike).
 *
 * Changes are saved in one transaction. SettingCreatedEvent and SettingUpdatedEvent are dispatched after the flush;
 * SettingDeletedEvent before the removal is flushed, while the setting still has its id; all inside the transaction.
 * Setting groups dispatch no event; deleting one keeps its settings, without group.
 *
 * A settings import checks each setting and setting group of the file like create and update do, and saves them all
 * in one transaction, or none when one of them is invalid.
 */
final readonly class SettingManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private SettingRepository $settingRepository,
        private SettingGroupRepository $settingGroupRepository,
        private DocumentRepository $documentRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private SerializerInterface $serializer,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the setting, read its group or attach its document
     */
    public function checkCreate(Actor $actor, SettingInput $input): CheckResult
    {
        return $this->plan($actor, null, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the setting, read its group or attach its document
     * @throws ValidationFailedException when a value is invalid or the name already used
     */
    public function create(Actor $actor, SettingInput $input): Setting
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $setting] = $this->plan($actor, null, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $setting): Setting {
            $manager = $this->manager();
            $manager->persist($setting);
            $manager->flush();
            $this->eventDispatcher->dispatch(new SettingCreatedEvent($setting));
            $this->log($actor, 'setting.%name%.created', $setting);

            return $setting;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the setting, read its new group or attach its new document
     */
    public function checkUpdate(Actor $actor, Setting $setting, SettingInput $input): CheckResult
    {
        return $this->plan($actor, $setting, self::secretInput($setting, $input))[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the setting, read its new group or attach its new document
     * @throws ValidationFailedException when a value is invalid or the name already used
     */
    public function update(Actor $actor, Setting $setting, SettingInput $input): Setting
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $input = self::secretInput($setting, $input);
        [$result] = $this->plan($actor, $setting, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $setting;
        }

        return $this->transactionRunner->run(function () use ($actor, $setting, $input): Setting {
            self::apply($setting, $input);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new SettingUpdatedEvent($setting));
            $this->log($actor, 'setting.%name%.updated', $setting);

            return $setting;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not delete the setting
     */
    public function checkDelete(Actor $actor, Setting $setting): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::DELETE, $setting);

        return new CheckResult(changes: [
            self::path($setting).'name' => ['from' => $setting->getName(), 'to' => null],
        ]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the setting
     */
    public function delete(Actor $actor, Setting $setting): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $setting);

        $this->transactionRunner->run(function () use ($actor, $setting): void {
            $this->eventDispatcher->dispatch(new SettingDeletedEvent($setting));
            $this->log($actor, 'setting.%name%.deleted', $setting);
            $manager = $this->manager();
            $manager->remove($setting);
            $manager->flush();
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not create the setting group
     */
    public function checkCreateGroup(Actor $actor, SettingGroupInput $input): CheckResult
    {
        return $this->planGroup($actor, null, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the setting group
     * @throws ValidationFailedException when the name is invalid or already used
     */
    public function createGroup(Actor $actor, SettingGroupInput $input): SettingGroup
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $group] = $this->planGroup($actor, null, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $group): SettingGroup {
            $this->manager()->persist($group);
            $this->manager()->flush();
            $this->log($actor, 'settingGroup.%name%.created', $group);

            return $group;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the setting group
     */
    public function checkUpdateGroup(Actor $actor, SettingGroup $group, SettingGroupInput $input): CheckResult
    {
        return $this->planGroup($actor, $group, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the setting group
     * @throws ValidationFailedException when the name is invalid or already used
     */
    public function updateGroup(Actor $actor, SettingGroup $group, SettingGroupInput $input): SettingGroup
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result] = $this->planGroup($actor, $group, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $group;
        }

        return $this->transactionRunner->run(function () use ($actor, $group, $input): SettingGroup {
            self::applyGroup($group, $input);
            $this->log($actor, 'settingGroup.%name%.updated', $group);

            return $group;
        });
    }

    /**
     * The settings of the group are kept, without group: the check counts them as a warning.
     *
     * @throws AccessDeniedException when the actor may not delete the setting group
     */
    public function checkDeleteGroup(Actor $actor, SettingGroup $group): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::DELETE, $group);
        $count = $this->settingRepository->count(['settingGroup' => $group]);

        return new CheckResult(changes: [
            self::groupPath($group).'name' => ['from' => $group->getName(), 'to' => null],
        ], warnings: $count > 0 ? [$this->translator->trans('setting_group.delete.settings_kept', ['%count%' => $count])] : []);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the setting group
     */
    public function deleteGroup(Actor $actor, SettingGroup $group): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDeleteGroup($actor, $group);

        $this->transactionRunner->run(function () use ($actor, $group): void {
            $this->log($actor, 'settingGroup.%name%.deleted', $group);
            // Settings lose their group, as the foreign key does: a later flush must not re-insert it (cascade persist).
            foreach ($this->settingRepository->findByGroup($group) as $setting) {
                $setting->setSettingGroup(null);
            }
            $this->manager()->remove($group);
        });
    }

    /**
     * Checks a settings import: the JSON list export() writes. Each setting is matched by its normalized name, and its
     * setting group by name; a setting is created or updated, a group created or its inMenu flag updated, like
     * create(), update(), createGroup() and updateGroup() do, votes included. A missing key keeps the stored value, and
     * so does a null visible, secret, type or setting group; a null description or defaultValues clears it. The value only
     * initializes a new setting: a stored value is never overwritten. Violation paths start with the index of the
     * setting, e.g. "[2][value]".
     *
     * @throws AccessDeniedException when the actor may not access settings, or create or change one of them
     */
    public function checkImport(Actor $actor, string $json): CheckResult
    {
        return $this->planImport($actor, $json)[0];
    }

    /**
     * Imports every setting of the file in one transaction, or none: SettingCreatedEvent and SettingUpdatedEvent are
     * dispatched after the flush, for each created or changed setting.
     *
     * @return list<Setting> the settings of the file, in its order
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not access settings, or create or change one of them
     * @throws ValidationFailedException when the file or one of its settings is invalid
     */
    public function import(Actor $actor, string $json): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $groupWrites, $writes, $settings] = $this->planImport($actor, $json);
        // The file is not attached to the exception: it holds setting values.
        $result->throwIfInvalid(null);

        return $this->transactionRunner->run(function () use ($actor, $groupWrites, $writes, $settings): array {
            $manager = $this->manager();
            foreach ($groupWrites as [$stored, $input, $copy]) {
                null === $stored ? $manager->persist($copy) : self::applyGroup($stored, $input);
            }
            foreach ($writes as [$stored, $input, $copy]) {
                null === $stored ? $manager->persist($copy) : self::apply($stored, $input);
            }
            $manager->flush();
            foreach ($groupWrites as [$stored, , $copy]) {
                $this->log($actor, null === $stored ? 'settingGroup.%name%.created' : 'settingGroup.%name%.updated', $stored ?? $copy);
            }
            foreach ($writes as [$stored, , $copy]) {
                $setting = $stored ?? $copy;
                $this->eventDispatcher->dispatch(null === $stored ? new SettingCreatedEvent($setting) : new SettingUpdatedEvent($setting));
                $this->log($actor, null === $stored ? 'setting.%name%.created' : 'setting.%name%.updated', $setting);
            }

            return $settings;
        });
    }

    /**
     * Exports the settings of a group, or every setting, in the format import() reads. Values are not exported, secret
     * or not: the secret flag is.
     *
     * @throws AccessDeniedException when the actor may not access settings or read the group
     */
    public function export(Actor $actor, ?SettingGroup $group = null): string
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_SETTINGS');
        if (null !== $group) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::READ, $group);
        }

        return $this->serializer->serialize($this->settingRepository->findForExport($group), 'json', ['groups' => ['setting']]);
    }

    /**
     * @return array{
     *     CheckResult,
     *     list<array{?SettingGroup, SettingGroupInput, SettingGroup}>,
     *     list<array{?Setting, SettingInput, Setting}>,
     *     list<Setting>,
     * } the check result, the groups and settings to save (stored entity or null, input, detached copy), and the
     *   settings of the file
     */
    private function planImport(Actor $actor, string $json): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_SETTINGS');
        $entries = null;
        $violations = $this->validator->validate($json, [new Assert\NotBlank(), new Assert\Json()]);
        if (0 === $violations->count()) {
            $entries = json_decode($json, true);
            $violations = $this->validator->validate($entries, self::importConstraints());
        }
        if ($violations->count() > 0 || !\is_array($entries)) {
            return [new CheckResult($violations), [], [], []];
        }
        /** @var list<array{name: string, description?: ?string, visible?: ?bool, secret?: ?bool, type?: ?int, defaultValues?: ?string, settingGroup?: ?array{name: string, inMenu?: ?bool}, value?: scalar|null}> $entries */
        $violations = new ConstraintViolationList();
        $changes = [];

        // One plan for each setting group, from its first occurrence.
        $groups = [];
        $groupWrites = [];
        foreach ($entries as $i => $entry) {
            $data = $entry['settingGroup'] ?? null;
            if (null === $data || isset($groups[$key = UniqueViolations::collationKey($data['name'])])) {
                continue;
            }
            $stored = $this->settingGroupRepository->findOneByName($data['name']);
            $input = new SettingGroupInput($stored?->getName() ?? $data['name'], $data['inMenu'] ?? $stored?->isInMenu() ?? false);
            [$result, $copy] = $this->planGroup($actor, $stored, $input);
            self::addImportResult($violations, $changes, $result, $i, '[settingGroup]', null === $stored);
            $groups[$key] = $stored ?? $copy;
            if ([] !== $result->changes) {
                $groupWrites[] = [$stored, $input, $copy];
            }
        }

        $names = [];
        $writes = [];
        $settings = [];
        foreach ($entries as $i => $entry) {
            $name = (new Setting())->setName($entry['name'])->getName();
            if (isset($names[$name])) {
                $violations->add($this->violation($entries, 'This value is already used.', sprintf('[%d][name]', $i), $entry['name']));
                continue;
            }
            $names[$name] = true;
            $stored = '' !== $name ? $this->settingRepository->findOneByName($name) : null;
            $group = $entry['settingGroup'] ?? null;
            $type = $entry['type'] ?? null;
            $input = new SettingInput(
                $name,
                \array_key_exists('description', $entry) ? $entry['description'] : $stored?->getDescription(),
                $entry['visible'] ?? $stored?->isVisible() ?? true,
                null !== $type ? FieldType::from($type) : $stored?->getType() ?? FieldType::STRING_T,
                null !== $group ? $groups[UniqueViolations::collationKey($group['name'])] : $stored?->getSettingGroup(),
                \array_key_exists('defaultValues', $entry) ? $entry['defaultValues'] : $stored?->getDefaultValues(),
                // A file value only initializes a new setting: re-importing a file (e.g. on install) keeps stored values.
                null === $stored ? $entry['value'] ?? null : $stored->getRawValue(),
                $entry['secret'] ?? $stored?->isSecret() ?? false,
            );
            $input = self::secretInput($stored, $input);
            [$result, $copy] = $this->plan($actor, $stored, $input);
            self::addImportResult($violations, $changes, $result, $i, '', null === $stored);
            $settings[] = $stored ?? $copy;
            if (null === $stored || [] !== $result->changes) {
                $writes[] = [$stored, $input, $copy];
            }
        }

        return [new CheckResult($violations, $changes), $groupWrites, $writes, $settings];
    }

    private static function importConstraints(): Constraint
    {
        $types = array_map(fn (FieldType $type) => $type->value, Setting::$availableTypes);

        return new Assert\Sequentially([
            new Assert\NotNull(),
            new Assert\Type('list'),
            new Assert\All(new Assert\Collection(fields: [
                'name' => [new Assert\Type('string'), new Assert\NotBlank()],
                'description' => new Assert\Optional(new Assert\Type('string')),
                'visible' => new Assert\Optional(new Assert\Type('bool')),
                'secret' => new Assert\Optional(new Assert\Type('bool')),
                'type' => new Assert\Optional(new Assert\Sequentially([new Assert\Type('int'), new Assert\Choice(choices: $types)])),
                'defaultValues' => new Assert\Optional(new Assert\Type('string')),
                'settingGroup' => new Assert\Optional(new Assert\Collection(fields: [
                    'name' => [new Assert\Type('string'), new Assert\NotBlank()],
                    'inMenu' => new Assert\Optional(new Assert\Type('bool')),
                ], allowExtraFields: true)),
                'value' => new Assert\Optional(new Assert\Type('scalar')),
            ], allowExtraFields: true)),
        ]);
    }

    /**
     * Adds the violations and changes of the setting, or setting group, at index $i of an import: violation paths
     * start with "[$i]$path", and the changes of a new entity are keyed ".../new-$i/...".
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     */
    private static function addImportResult(ConstraintViolationList $violations, array &$changes, CheckResult $result, int $i, string $path, bool $new): void
    {
        $prefix = sprintf('[%d]%s', $i, $path);
        foreach ($result->violations as $violation) {
            $violations->add(ImportViolation::atPath($violation, $prefix));
        }
        foreach ($result->changes as $key => $change) {
            $changes[$new ? str_replace('/new/', sprintf('/new-%d/', $i), $key) : $key] = $change;
        }
    }

    /**
     * @return array{CheckResult, Setting} the check result and the detached setting holding the new values
     */
    private function plan(Actor $actor, ?Setting $setting, SettingInput $input): array
    {
        $copy = self::apply(new Setting(), $input);
        if (null === $setting) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::EDIT, $setting);
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::EDIT, $copy);
        }
        $group = $copy->getSettingGroup();
        if (null !== $group && $group !== $setting?->getSettingGroup()) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::READ, $group);
        }

        $from = null !== $setting ? self::values($setting) : [];
        $to = self::values($copy);
        $violations = $this->validate($copy, $setting);
        if (!\in_array($copy->getType(), Setting::$availableTypes, true)) {
            $violations->add($this->violation($copy, 'The value you selected is not a valid choice.', 'type', $copy->getType()->value));
        }
        // Stored values may predate these rules: only a new value, or a value of a new type, is checked. A stored secret
        // value is never checked (secretInput() clears it on a new type), a given one always.
        $value = $copy->getRawValue();
        $secretGiven = null !== $setting && $setting->isSecret() && self::givesValue($setting, $input);
        if (null !== $value && '' !== $value && ($secretGiven || $value !== ($from['value'] ?? null) || $to['type'] !== ($from['type'] ?? null))) {
            $violations->addAll($this->validator->startContext()->atPath('value')->validate($value, $this->valueConstraints($copy))->getViolations());
            if ($copy->isDocuments()) {
                $document = $this->documentRepository->find((int) $value);
                if (null === $document) {
                    $violations->add($this->violation($copy, 'This document does not exist.', 'value', $value));
                } else {
                    $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::ATTACH, $document);
                }
            }
        }

        $changes = self::changes(self::path($setting), $from, $to);
        // Whether a value given to a secret setting equals the stored one is never told.
        if ($secretGiven || (isset($changes[$key = self::path($setting).'value']) && ($copy->isSecret() || $setting?->isSecret()))) {
            $changes[self::path($setting).'value'] = ['from' => null, 'to' => null];
        }

        return [new CheckResult($violations, $changes), $copy];
    }

    /**
     * @return array{CheckResult, SettingGroup} the check result and the detached setting group holding the new values
     */
    private function planGroup(Actor $actor, ?SettingGroup $group, SettingGroupInput $input): array
    {
        $copy = self::applyGroup(new SettingGroup(), $input);
        if (null === $group) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::EDIT, $group);
            $this->authorizationChecker->denyAccessUnlessGranted($actor, SettingVoter::EDIT, $copy);
        }
        $from = null !== $group ? self::groupValues($group) : [];
        $to = self::groupValues($copy);

        return [new CheckResult($this->validate($copy, $group), self::changes(self::groupPath($group), $from, $to)), $copy];
    }

    private function validate(PersistableInterface $copy, ?PersistableInterface $stored): ConstraintViolationList
    {
        return UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $stored);
    }

    /**
     * @return list<Constraint>
     */
    private function valueConstraints(Setting $setting): array
    {
        return match ($setting->getType()) {
            FieldType::EMAIL_T => [new Assert\Email()],
            FieldType::INTEGER_T => [new Assert\Regex('/^-?\d+$/')],
            FieldType::DECIMAL_T, FieldType::DOCUMENTS_T => [new Assert\Type('numeric')],
            FieldType::DATETIME_T => [new Assert\DateTime(\DateTimeInterface::ATOM)],
            FieldType::JSON_T => [new Assert\Json()],
            FieldType::YAML_T => [new Assert\Yaml()],
            FieldType::ENUM_T => [new Assert\Choice(choices: array_map(trim(...), explode(',', $setting->getDefaultValues() ?? '')))],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private static function changes(string $path, array $from, array $to): array
    {
        $changes = [];
        foreach ($to as $field => $value) {
            if (($from[$field] ?? null) !== $value) {
                $changes[$path.$field] = ['from' => $from[$field] ?? null, 'to' => $value];
            }
        }

        return $changes;
    }

    /**
     * Secret values are write-only: without a given value, a stored secret setting keeps its value, or loses it when
     * made non-secret or given another type (the stored value is never validated against a new type).
     */
    private static function secretInput(?Setting $setting, SettingInput $input): SettingInput
    {
        if (null === $setting || !$setting->isSecret() || self::givesValue($setting, $input)) {
            return $input;
        }
        $input = clone $input;
        $input->value = $input->secret && $input->type === $setting->getType() ? $setting->getRawValue() : null;

        return $input;
    }

    /**
     * Whether the input gives a value to the stored setting: SettingInput::$valueGiven, or a value other than the
     * stored one.
     */
    private static function givesValue(Setting $setting, SettingInput $input): bool
    {
        return $input->valueGiven || (new Setting())->setValue($input->value)->getRawValue() !== $setting->getRawValue();
    }

    private static function apply(Setting $setting, SettingInput $input): Setting
    {
        return $setting
            ->setName($input->name)
            ->setDescription($input->description)
            ->setVisible($input->visible)
            ->setType($input->type)
            ->setSettingGroup($input->settingGroup)
            ->setDefaultValues($input->defaultValues)
            ->setValue($input->value)
            ->setSecret($input->secret);
    }

    private static function applyGroup(SettingGroup $group, SettingGroupInput $input): SettingGroup
    {
        return $group->setName($input->name)->setInMenu($input->inMenu);
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(Setting $setting): array
    {
        return [
            'name' => $setting->getName(),
            'description' => $setting->getDescription(),
            'visible' => $setting->isVisible(),
            'secret' => $setting->isSecret(),
            'type' => $setting->getType()->value,
            'settingGroup' => $setting->getSettingGroup()?->getName(), // by name: a group created by the same import has no id yet
            'defaultValues' => $setting->getDefaultValues(),
            'value' => $setting->getRawValue(),
        ];
    }

    /**
     * @return array{name: string, inMenu: bool}
     */
    private static function groupValues(SettingGroup $group): array
    {
        return ['name' => $group->getName(), 'inMenu' => $group->isInMenu()];
    }

    private static function path(?Setting $setting): string
    {
        return sprintf('settings/%s/', $setting?->getId() ?? 'new');
    }

    private static function groupPath(?SettingGroup $group): string
    {
        return sprintf('setting_groups/%s/', $group?->getId() ?? 'new');
    }

    /**
     * Only the name is logged, never the value.
     */
    private function log(Actor $actor, string $message, Setting|SettingGroup $entity): void
    {
        $context = ['entity' => $entity];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => $entity->getName()]), $context);
    }

    private function violation(mixed $root, string $message, string $path, mixed $invalidValue): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $root, $path, $invalidValue);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Setting::class)
            ?? throw new \LogicException('No entity manager for settings.');
    }
}
