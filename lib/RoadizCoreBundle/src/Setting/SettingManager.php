<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Setting;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingUpdatedEvent;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Repository\SettingRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\SettingVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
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
 * document). Setting values are never logged.
 *
 * Changes are saved in one transaction. SettingCreatedEvent and SettingUpdatedEvent are dispatched after the flush;
 * SettingDeletedEvent before the removal is flushed, while the setting still has its id; all inside the transaction.
 * Setting groups dispatch no event; deleting one keeps its settings, without group.
 */
final readonly class SettingManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private SettingRepository $settingRepository,
        private DocumentRepository $documentRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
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
        return $this->plan($actor, $setting, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the setting, read its new group or attach its new document
     * @throws ValidationFailedException when a value is invalid or the name already used
     */
    public function update(Actor $actor, Setting $setting, SettingInput $input): Setting
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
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
        ], warnings: $count > 0 ? [sprintf('%d settings are kept without group.', $count)] : []);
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
            $this->manager()->remove($group);
        });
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
            $violations->add(new ConstraintViolation(
                'The value you selected is not a valid choice.',
                'The value you selected is not a valid choice.',
                [],
                $copy,
                'type',
                $copy->getType()->value,
            ));
        }
        // Stored values may predate these rules: only a new value, or a value of a new type, is checked.
        $value = $copy->getRawValue();
        if (null !== $value && '' !== $value && ($value !== ($from['value'] ?? null) || $to['type'] !== ($from['type'] ?? null))) {
            $violations->addAll($this->validator->startContext()->atPath('value')->validate($value, $this->valueConstraints($copy))->getViolations());
            if ($copy->isDocuments()) {
                $document = $this->documentRepository->find((int) $value);
                if (null === $document) {
                    $violations->add(new ConstraintViolation('This document does not exist.', 'This document does not exist.', [], $copy, 'value', $value));
                } else {
                    $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::ATTACH, $document);
                }
            }
        }

        return [new CheckResult($violations, self::changes(self::path($setting), $from, $to)), $copy];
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
        $violations = new ConstraintViolationList();
        foreach ($this->validator->validate($copy) as $violation) {
            if (self::isOwnDuplicate($violation, $stored)) {
                continue;
            }
            $violations->add($violation);
        }

        return $violations;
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

    private static function apply(Setting $setting, SettingInput $input): Setting
    {
        return $setting
            ->setName($input->name)
            ->setDescription($input->description)
            ->setVisible($input->visible)
            ->setType($input->type)
            ->setSettingGroup($input->settingGroup)
            ->setDefaultValues($input->defaultValues)
            ->setValue($input->value);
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
            'type' => $setting->getType()->value,
            'settingGroup' => $setting->getSettingGroup()?->getId(),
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

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Setting::class)
            ?? throw new \LogicException('No entity manager for settings.');
    }

    /**
     * Whether $violation is a uniqueness violation found only on $stored itself: the validated copy is not the stored
     * entity, and the database collation may ignore case and accents.
     */
    private static function isOwnDuplicate(ConstraintViolationInterface $violation, ?object $stored): bool
    {
        $found = $violation->getCause();
        if (null === $stored || UniqueEntity::NOT_UNIQUE_ERROR !== $violation->getCode() || !is_iterable($found)) {
            return false;
        }
        foreach ($found as $entity) {
            if ($entity !== $stored) {
                return false;
            }
        }

        return true;
    }
}
