<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Translation;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationUpdatedEvent;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TranslationVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, updates, makes default and deletes translations on behalf of an actor.
 *
 * Votes TranslationVoter (CREATE on the new translation, EDIT on the translation before and after the change,
 * MAKE_DEFAULT, DELETE). Values are validated on a detached copy (entity constraints, and a new locale among
 * Translation::$availableLocales). The default translation can never be disabled nor deleted, and an unavailable
 * translation cannot become the default one. Deleting a translation deletes its node-sources and its tag, document
 * and folder translations: the check counts them as warnings.
 *
 * Changes are saved in one transaction. TranslationCreatedEvent and TranslationUpdatedEvent are dispatched after the
 * flush; TranslationDeletedEvent before the removal is flushed, while the translation still has its id; all inside
 * the transaction.
 */
final readonly class TranslationManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private TranslationRepository $translationRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the translation
     */
    public function checkCreate(Actor $actor, TranslationInput $input): CheckResult
    {
        return $this->plan($actor, null, $input)[0];
    }

    /**
     * Creates a translation, which is not the default one.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the translation
     * @throws ValidationFailedException when a value is invalid or already used
     */
    public function create(Actor $actor, TranslationInput $input): Translation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $translation] = $this->plan($actor, null, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $translation): Translation {
            $manager = $this->manager();
            $manager->persist($translation);
            $manager->flush();
            $this->eventDispatcher->dispatch(new TranslationCreatedEvent($translation));
            $this->log($actor, 'translation.%name%.created', $translation);

            return $translation;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the translation
     */
    public function checkUpdate(Actor $actor, Translation $translation, TranslationInput $input): CheckResult
    {
        return $this->plan($actor, $translation, $input)[0];
    }

    /**
     * Changes the values of a translation, its availability included.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the translation
     * @throws ValidationFailedException when a value is invalid or already used, or the default translation is disabled
     */
    public function update(Actor $actor, Translation $translation, TranslationInput $input): Translation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result] = $this->plan($actor, $translation, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $translation;
        }

        return $this->transactionRunner->run(function () use ($actor, $translation, $input): Translation {
            self::apply($translation, $input);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new TranslationUpdatedEvent($translation));
            $this->log($actor, 'translation.%name%.updated', $translation);

            return $translation;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not make the translation default
     */
    public function checkMakeDefault(Actor $actor, Translation $translation): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, TranslationVoter::MAKE_DEFAULT, $translation);
        $violations = new ConstraintViolationList();
        if (!$translation->isAvailable()) {
            $violations->add($this->violation($translation, 'translation.%name%.unavailable_cannot_be_default', 'available'));
        }
        if ($translation->isDefaultTranslation()) {
            return new CheckResult($violations);
        }
        $changes = [];
        foreach ($this->translationRepository->findDefaults() as $default) {
            $changes[self::path($default).'defaultTranslation'] = ['from' => true, 'to' => false];
        }
        $changes[self::path($translation).'defaultTranslation'] = ['from' => false, 'to' => true];

        return new CheckResult($violations, $changes);
    }

    /**
     * Makes the translation the only default one.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not make the translation default
     * @throws ValidationFailedException when the translation is not available
     */
    public function makeDefault(Actor $actor, Translation $translation): Translation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkMakeDefault($actor, $translation)->throwIfInvalid($translation);
        if ($translation->isDefaultTranslation()) {
            return $translation;
        }

        return $this->transactionRunner->run(function () use ($actor, $translation): Translation {
            // Locked: two concurrent calls cannot leave two default translations.
            foreach ($this->translationRepository->findDefaults(true) as $default) {
                $default->setDefaultTranslation(false);
            }
            $translation->setDefaultTranslation(true);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new TranslationUpdatedEvent($translation));
            $this->log($actor, 'translation.%name%.made_default', $translation);

            return $translation;
        });
    }

    /**
     * The default translation and the last translation cannot be deleted. The contents deleted with the translation
     * are counted as warnings.
     *
     * @throws AccessDeniedException when the actor may not delete the translation
     */
    public function checkDelete(Actor $actor, Translation $translation): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, TranslationVoter::DELETE, $translation);
        $violations = new ConstraintViolationList();
        if ($translation->isDefaultTranslation()) {
            $violations->add($this->violation($translation, 'translation.%name%.cannot_delete_default_translation', ''));
        } elseif ($this->translationRepository->count([]) <= 1) {
            $violations->add($this->violation($translation, 'translation.%name%.last_cannot_be_deleted', ''));
        }

        $warnings = [];
        foreach ($this->translationRepository->countUsage($translation) as $contents => $count) {
            if ($count > 0) {
                $warnings[] = sprintf('%d %s are deleted with this translation.', $count, match ($contents) {
                    'nodeSources' => 'node-sources',
                    'tagTranslations' => 'tag translations',
                    'documentTranslations' => 'document translations',
                    'folderTranslations' => 'folder translations',
                });
            }
        }

        return new CheckResult($violations, [
            self::path($translation).'locale' => ['from' => $translation->getLocale(), 'to' => null],
        ], $warnings);
    }

    /**
     * Deletes the translation, its node-sources and its tag, document and folder translations.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not delete the translation
     * @throws ValidationFailedException when the translation is the default or the last one
     */
    public function delete(Actor $actor, Translation $translation): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $translation)->throwIfInvalid($translation);

        $this->transactionRunner->run(function () use ($actor, $translation): void {
            $this->eventDispatcher->dispatch(new TranslationDeletedEvent($translation));
            $this->log($actor, 'translation.%name%.deleted', $translation);
            $manager = $this->manager();
            $manager->remove($translation);
            $manager->flush();
        });
    }

    /**
     * @return array{CheckResult, Translation} the check result and the detached translation holding the new values
     */
    private function plan(Actor $actor, ?Translation $translation, TranslationInput $input): array
    {
        $copy = self::apply(new Translation(), $input);
        if (null === $translation) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, TranslationVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, TranslationVoter::EDIT, $translation);
            $this->authorizationChecker->denyAccessUnlessGranted($actor, TranslationVoter::EDIT, $copy);
        }

        $from = null !== $translation ? self::values($translation) : [];
        $to = self::values($copy);
        $violations = new ConstraintViolationList();
        foreach ($this->validator->validate($copy) as $violation) {
            if (self::isOwnDuplicate($violation, $translation)) {
                continue;
            }
            $violations->add($violation);
        }
        // Existing translations may use a locale outside the list: only a new locale is checked.
        if ($copy->getLocale() !== $translation?->getLocale() && !\array_key_exists($copy->getLocale(), Translation::$availableLocales)) {
            $violations->add(new ConstraintViolation(
                'The value you selected is not a valid choice.',
                'The value you selected is not a valid choice.',
                [],
                $copy,
                'locale',
                $copy->getLocale(),
            ));
        }
        if (null !== $translation && $translation->isDefaultTranslation() && !$copy->isAvailable()) {
            $violations->add($this->violation($translation, 'translation.%name%.default_cannot_be_disabled', 'available'));
        }

        $changes = [];
        foreach ($to as $field => $value) {
            if (($from[$field] ?? null) !== $value) {
                $changes[self::path($translation).$field] = ['from' => $from[$field] ?? null, 'to' => $value];
            }
        }

        return [new CheckResult($violations, $changes), $copy];
    }

    private static function apply(Translation $translation, TranslationInput $input): Translation
    {
        return $translation
            ->setName($input->name)
            ->setLocale($input->locale ?? '')
            ->setAvailable($input->available)
            ->setOverrideLocale($input->overrideLocale);
    }

    /**
     * @return array{name: string, locale: string, available: bool, overrideLocale: string|null}
     */
    private static function values(Translation $translation): array
    {
        return [
            'name' => $translation->getName(),
            'locale' => $translation->getLocale(),
            'available' => $translation->isAvailable(),
            'overrideLocale' => $translation->getOverrideLocale(),
        ];
    }

    private static function path(?Translation $translation): string
    {
        return sprintf('translations/%s/', $translation?->getId() ?? 'new');
    }

    private function violation(Translation $translation, string $message, string $path): ConstraintViolation
    {
        $parameters = ['%name%' => $translation->getName()];

        return new ConstraintViolation($this->translator->trans($message, $parameters), $message, $parameters, $translation, $path, null);
    }

    private function log(Actor $actor, string $message, Translation $translation): void
    {
        $context = ['entity' => $translation];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => $translation->getName()]), $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Translation::class)
            ?? throw new \LogicException('No entity manager for translations.');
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
