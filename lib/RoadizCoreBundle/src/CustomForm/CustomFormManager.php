<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldTranslation;
use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\EntityHandler\CustomFormHandler;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use RZ\Roadiz\CoreBundle\Repository\CustomFormFieldAttributeRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesCustomFormsRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, edits, duplicates and deletes custom forms, configures their CRM webhook, creates, edits, orders and
 * deletes their fields, and deletes and exports their answers, on behalf of an actor.
 *
 * Votes CustomFormVoter: CREATE on the new custom form, EDIT, DELETE, DUPLICATE on the source and CREATE on the copy,
 * EDIT_WEBHOOK, and EDIT_RETENTION when a retention time is set or changed. Deleting a custom form that has answers
 * also votes CustomFormAnswerVoter::DELETE_ANSWERS. Values are validated on a detached copy, only the changed ones on
 * edition. The technical name is derived from the display name on creation, then fixed. Changes are saved in one
 * transaction; no domain event is dispatched.
 * Custom forms are embedded in nodes-sources: editing or deleting one, its translations or its fields requests a cache
 * purge (CachePurgeRequestEvent) once committed. Creating, duplicating and configuring the webhook do not, as no
 * published content shows them yet.
 * Deleting a custom form deletes its fields, its answers and their private attachments (files are removed after the
 * commit). A check result never holds answer data nor webhook configuration values.
 *
 * Fields: creating one votes EDIT on the custom form and CREATE on the field, editing EDIT on the field, deleting
 * DELETE on the field, and ordering EDIT on the custom form. A field name is derived from its label on creation, with a
 * numeric suffix when the custom form already has it, then fixed; an explicit name must be unused in the custom form.
 * Field values are validated on a detached copy, only the changed ones on edition.
 *
 * Answers: deleting one votes CustomFormAnswerVoter::DELETE, marking one as processed or not PROCESS, exporting them
 * EXPORT_ANSWERS on the custom form. Logs and check results only hold answer identifiers and counts, never values,
 * IP addresses nor emails. Processing is one conditional UPDATE: of concurrent calls, only one writes and logs. The
 * processing user identifier is kept while the account exists: it is set to null when the user is deleted.
 *
 * Translations: editing the values of a custom form or a field in a non-default translation votes EDIT on it. The
 * default translation values are the custom form and field own values. A translation without any value is deleted.
 * Translated choice labels are keyed by the default translation choice, which answers store.
 */
final readonly class CustomFormManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private CustomFormAnswerRepository $customFormAnswerRepository,
        private CustomFormFieldAttributeRepository $customFormFieldAttributeRepository,
        private NodesCustomFormsRepository $nodesCustomFormsRepository,
        private CustomFormWebhookProviderRegistry $webhookProviderRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private CustomFormAnswerSerializer $answerSerializer,
        private DeferredEffects $deferredEffects,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the custom form or set its retention time
     */
    public function checkCreate(Actor $actor, CustomFormInput $input): CheckResult
    {
        return $this->plan($actor, null, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the custom form or set its retention time
     * @throws ValidationFailedException when a value is invalid or the name is already used
     */
    public function create(Actor $actor, CustomFormInput $input): CustomForm
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreate($actor, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $input): CustomForm {
            $customForm = self::apply(new CustomForm(), $input);
            $this->manager()->persist($customForm);
            $this->manager()->flush();
            $this->log($actor, '%namespace%.%item%.was_created', $customForm);

            return $customForm;
        });
    }

    /**
     * The technical name is kept.
     *
     * @throws AccessDeniedException when the actor may not edit the custom form or change its retention time
     */
    public function checkUpdate(Actor $actor, CustomForm $customForm, CustomFormInput $input): CheckResult
    {
        return $this->plan($actor, $customForm, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the custom form or change its retention time
     * @throws ValidationFailedException when a value is invalid
     */
    public function update(Actor $actor, CustomForm $customForm, CustomFormInput $input): CustomForm
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdate($actor, $customForm, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $customForm;
        }

        return $this->transactionRunner->run(function () use ($actor, $customForm, $input): CustomForm {
            self::apply($customForm, $input);
            $this->log($actor, '%namespace%.%item%.was_updated', $customForm);
            $this->purgeHttpCache();

            return $customForm;
        });
    }

    /**
     * Fields, answers and their private attachments are deleted with the custom form, and nodes lose it: the check
     * counts them as warnings.
     *
     * @throws AccessDeniedException when the actor may not delete the custom form, or its answers
     */
    public function checkDelete(Actor $actor, CustomForm $customForm): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::DELETE, $customForm);
        $answers = $this->customFormAnswerRepository->countByCustomForm($customForm);
        $warnings = [];
        if ($answers > 0) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormAnswerVoter::DELETE_ANSWERS, $customForm);
            $warnings[] = $this->translator->trans('custom_form.delete.answers_deleted', [
                '%count%' => $answers,
                '%documents%' => $this->customFormFieldAttributeRepository->countDocumentsByCustomForm($customForm),
            ]);
        }
        $nodes = $this->nodesCustomFormsRepository->countNodesByCustomForm($customForm);
        if ($nodes > 0) {
            $warnings[] = $this->translator->trans('custom_form.delete.nodes_lose_it', ['%count%' => $nodes]);
        }

        return new CheckResult(changes: [
            self::path($customForm).'name' => ['from' => $customForm->getName(), 'to' => null],
        ], warnings: $warnings);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the custom form, or its answers
     */
    public function delete(Actor $actor, CustomForm $customForm): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $customForm);

        $this->transactionRunner->run(function () use ($actor, $customForm): void {
            $this->log($actor, '%namespace%.%item%.was_deleted', $customForm);
            $this->manager()->remove($customForm);
            $this->purgeHttpCache();
        });
    }

    /**
     * The copy gets the fields, the retention time and the webhook of the custom form, not its answers; an enabled
     * webhook is a warning.
     *
     * @throws AccessDeniedException when the actor may not duplicate the custom form or create the copy
     */
    public function checkDuplicate(Actor $actor, CustomForm $customForm): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::DUPLICATE, $customForm);
        $copy = clone $customForm;
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::CREATE, $copy);

        // The copy is not validated: a custom form saved before its constraints existed may still be duplicated.
        return new CheckResult(
            changes: [self::path(null).'name' => ['from' => null, 'to' => $copy->getName()]],
            warnings: $copy->isWebhookEnabled() ? [$this->translator->trans('custom_form.duplicate.webhook_enabled')] : [],
        );
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not duplicate the custom form or create the copy
     */
    public function duplicate(Actor $actor, CustomForm $customForm): CustomForm
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDuplicate($actor, $customForm);

        return $this->transactionRunner->run(function () use ($actor, $customForm): CustomForm {
            $copy = clone $customForm;
            foreach ($copy->getFields() as $field) {
                $this->manager()->persist($field);
            }
            $this->manager()->persist($copy);
            $this->manager()->flush();
            $this->logger->info($this->translator->trans('duplicated.custom.form.%name%', [
                '%name%' => $customForm->getDisplayName(),
            ]), $actor->logContext($copy));

            return $copy;
        });
    }

    /**
     * A webhook is enabled with a known provider and its required configuration; fields are mapped by name.
     *
     * @throws AccessDeniedException when the actor may not configure the webhook of the custom form
     */
    public function checkUpdateWebhook(Actor $actor, CustomForm $customForm, #[\SensitiveParameter] CustomFormWebhookInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT_WEBHOOK, $customForm);
        $violations = new ConstraintViolationList();
        $provider = null !== $input->provider ? $this->webhookProviderRegistry->getProvider($input->provider) : null;
        $toConfig = $this->currentExtraConfig($customForm, $input) ?? [];
        if (null !== $input->provider && null === $provider) {
            $violations->add($this->violation('The value you selected is not a valid choice.', $input, 'provider'));
        }
        if ($input->enabled && null === $input->provider) {
            $violations->add($this->violation('This value should not be blank.', $input, 'provider'));
        }
        $fieldNames = $customForm->getFieldsNames();
        $storedMapping = $customForm->getWebhookFieldMapping() ?? [];
        foreach ($input->fieldMapping ?? [] as $fieldName => $providerField) {
            if (!\in_array($fieldName, $fieldNames, true)) {
                if (\array_key_exists($fieldName, $storedMapping)) {
                    continue; // Mapping of a removed or renamed field: dropped on save.
                }
                $violations->add($this->violation('This field was not expected.', $input, sprintf('fieldMapping[%s]', $fieldName)));
            } elseif (null !== $providerField && (mb_strlen($providerField) > 255 || 1 !== preg_match('/^[a-zA-Z0-9._-]*$/', $providerField))) {
                $violations->add($this->violation('Provider field name can only contain alphanumeric characters, dots, hyphens, and underscores', $input, sprintf('fieldMapping[%s]', $fieldName)));
            }
        }
        if ($input->enabled && null !== $provider) {
            foreach ($provider->getConfigSchema() as $key => $field) {
                if (($field['required'] ?? false) && \in_array($toConfig[$key] ?? null, [null, ''], true)) {
                    $violations->add($this->violation('This value should not be blank.', $input, sprintf('extraConfig[%s]', $key)));
                }
            }
        }

        $changes = [];
        foreach ([
            'webhookEnabled' => [$customForm->isWebhookEnabled(), $input->enabled],
            'webhookProvider' => [$customForm->getWebhookProvider(), $input->provider],
            'webhookFieldMapping' => [$storedMapping, self::currentFieldMapping($customForm, $input) ?? []],
        ] as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[self::path($customForm).$field] = ['from' => $from, 'to' => $to];
            }
        }
        // The configuration may hold provider credentials: only the changed keys are reported, a given one always being
        // a change.
        $fromConfig = $customForm->getWebhookExtraConfig() ?? [];
        foreach (array_keys([...$fromConfig, ...$toConfig]) as $key) {
            if (\in_array((string) $key, $input->givenKeys, true) || ($fromConfig[$key] ?? null) !== ($toConfig[$key] ?? null)) {
                $changes[self::path($customForm).'webhookExtraConfig/'.$key] = ['from' => null, 'to' => null];
            }
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not configure the webhook of the custom form
     * @throws ValidationFailedException when the provider, a field mapping or a required configuration is invalid
     */
    public function updateWebhook(Actor $actor, CustomForm $customForm, #[\SensitiveParameter] CustomFormWebhookInput $input): CustomForm
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdateWebhook($actor, $customForm, $input);
        $result->throwIfInvalid($customForm);
        if ([] === $result->changes) {
            return $customForm;
        }

        return $this->transactionRunner->run(function () use ($actor, $customForm, $input): CustomForm {
            // Compared with the stored provider and configuration: before any change.
            $extraConfig = $this->currentExtraConfig($customForm, $input);
            $customForm->setWebhookEnabled($input->enabled)
                ->setWebhookProvider($input->provider)
                ->setWebhookFieldMapping(self::currentFieldMapping($customForm, $input))
                ->setWebhookExtraConfig($extraConfig);
            if ([] !== $input->givenKeys) {
                // Doctrine would leave the date unchanged when a given credential equals the stored one, which tells it.
                $customForm->setUpdatedAt(new \DateTime());
            }
            $this->log($actor, '%namespace%.%item%.was_updated', $customForm);

            return $customForm;
        });
    }

    /**
     * @return array<string, string|null>|null the mapping of the current fields only
     */
    private static function currentFieldMapping(CustomForm $customForm, CustomFormWebhookInput $input): ?array
    {
        if (null === $input->fieldMapping) {
            return null;
        }

        return array_intersect_key($input->fieldMapping, array_flip($customForm->getFieldsNames()));
    }

    /**
     * A stored value the input only repeats, without giving it (CustomFormWebhookInput::$givenKeys), is forgotten when
     * the provider changes, and a credential also when a URL changes or is given: a credential is only ever sent where
     * it was meant to go.
     *
     * @return array<string, mixed>|null
     */
    private function currentExtraConfig(CustomForm $customForm, #[\SensitiveParameter] CustomFormWebhookInput $input): ?array
    {
        if (null === $input->extraConfig) {
            return null;
        }
        $stored = $customForm->getWebhookExtraConfig() ?? [];
        $schema = null !== $input->provider ? $this->webhookProviderRegistry->getProvider($input->provider)?->getConfigSchema() ?? [] : [];
        $isGiven = static fn (int|string $key): bool => \in_array((string) $key, $input->givenKeys, true)
            || ($input->extraConfig[$key] ?? null) !== ($stored[$key] ?? null);
        $otherProvider = $input->provider !== $customForm->getWebhookProvider();
        $otherUrl = [] !== array_filter(
            array_keys(array_filter($schema, static fn (array $field) => 'url' === ($field['type'] ?? null))),
            $isGiven,
        );

        return array_filter(
            $input->extraConfig,
            static fn (int|string $key): bool => $isGiven($key) || !(
                ($schema[$key]['secret'] ?? false) ? $otherProvider || $otherUrl : $otherProvider && !isset($schema[$key])
            ),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Group labels are keyed by a group name of the custom form fields.
     *
     * @throws AccessDeniedException when the actor may not edit the custom form
     */
    public function checkTranslation(Actor $actor, CustomForm $customForm, TranslationInterface $translation, CustomFormTranslationInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT, $customForm);
        $values = $input->normalized();
        $violations = $this->translationViolations($translation, $input, $values);
        $groupNames = array_filter($customForm->getFields()->map(fn (CustomFormField $field) => $field->getGroupName())->toArray());
        foreach (array_keys($values->groupLabels) as $groupName) {
            if (!\in_array((string) $groupName, $groupNames, true)) {
                $violations->add($this->violation('This field was not expected.', $input, sprintf('groupLabels[%s]', $groupName)));
            }
        }

        $stored = $customForm->getTranslationFor($translation);

        return new CheckResult($violations, self::translationChanges(
            sprintf('%stranslations/%s/', self::path($customForm), $translation->getLocale()),
            [
                'displayName' => [$stored?->getDisplayName(), $values->displayName],
                'description' => [$stored?->getDescription(), $values->description],
                'email' => [$stored?->getEmail(), $values->email],
                'groupLabels' => [$stored?->getGroupLabels(), $values->groupLabels ?: null],
                'successMessage' => [$stored?->getSuccessMessage(), $values->successMessage],
                'confirmationEmailSubject' => [$stored?->getConfirmationEmailSubject(), $values->confirmationEmailSubject],
            ],
        ));
    }

    /**
     * Creates the translation when missing; returns null when the input has no value, as the translation is deleted.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the custom form
     * @throws ValidationFailedException when the translation is the default one, or a value is invalid
     */
    public function updateTranslation(Actor $actor, CustomForm $customForm, TranslationInterface $translation, CustomFormTranslationInput $input): ?CustomFormTranslation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkTranslation($actor, $customForm, $translation, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $customForm->getTranslationFor($translation);
        }

        return $this->transactionRunner->run(function () use ($actor, $customForm, $translation, $input): ?CustomFormTranslation {
            $values = $input->normalized();
            $customFormTranslation = $customForm->getTranslationFor($translation);
            if ($values->isEmpty()) {
                if (null !== $customFormTranslation) {
                    $customForm->getTranslations()->removeElement($customFormTranslation);
                    $this->manager()->remove($customFormTranslation);
                }
                $customFormTranslation = null;
            } else {
                if (null === $customFormTranslation) {
                    $customFormTranslation = new CustomFormTranslation($customForm, $translation);
                    $this->manager()->persist($customFormTranslation);
                }
                $customFormTranslation->setDisplayName($values->displayName)
                    ->setDescription($values->description)
                    ->setEmail($values->email)
                    ->setSuccessMessage($values->successMessage)
                    ->setConfirmationEmailSubject($values->confirmationEmailSubject)
                    ->setGroupLabels(CustomFormFieldTranslationInput::cleanMap($values->groupLabels) ?: null);
            }
            $this->manager()->flush();
            $this->log($actor, '%namespace%.%item%.was_updated', $customForm);
            $this->purgeHttpCache();

            return $customFormTranslation;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not delete the answer
     */
    public function checkDeleteAnswer(Actor $actor, CustomFormAnswer $answer): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormAnswerVoter::DELETE, $answer);

        return new CheckResult(changes: [
            sprintf('custom_form_answers/%s', $answer->getId()) => ['from' => $answer->getId(), 'to' => null],
        ]);
    }

    /**
     * Its values and private attachments are deleted with the answer (files are removed after the commit).
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the answer
     */
    public function deleteAnswer(Actor $actor, CustomFormAnswer $answer): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDeleteAnswer($actor, $answer);

        $this->transactionRunner->run(function () use ($actor, $answer): void {
            // The answer identifier only: its string value is its id.
            $this->logger->info(
                $this->translator->trans('customFormAnswer.%id%.deleted', ['%id%' => $answer->getId()]),
                $actor->logContext($answer),
            );
            $this->manager()->remove($answer);
            $this->manager()->flush();
        });
    }

    /**
     * Processing an answer that already is, or unprocessing one that is not, changes nothing.
     *
     * @throws AccessDeniedException when the actor may not process the answer
     */
    public function checkProcessAnswer(Actor $actor, CustomFormAnswer $answer, bool $processed = true): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormAnswerVoter::PROCESS, $answer);
        if ($processed === $answer->isProcessed()) {
            return new CheckResult();
        }

        return new CheckResult(changes: [
            sprintf('custom_form_answers/%s/processed', $answer->getId()) => ['from' => !$processed, 'to' => $processed],
        ]);
    }

    /**
     * Marks the answer as processed now by the actor (its user identifier, "system" for the system actor). An answer
     * already processed keeps its processing date and user.
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not process the answer
     */
    public function processAnswer(Actor $actor, CustomFormAnswer $answer): CustomFormAnswer
    {
        return $this->setAnswerProcessed($actor, $answer, true);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not process the answer
     */
    public function unprocessAnswer(Actor $actor, CustomFormAnswer $answer): CustomFormAnswer
    {
        return $this->setAnswerProcessed($actor, $answer, false);
    }

    /**
     * Only a local account is named: its identifier is cleared when the account is deleted. Other users (an OpenID
     * account without local user) stay anonymous, the console is `system`.
     */
    private function processedBy(Actor $actor): ?string
    {
        if ($actor->isSystem()) {
            return 'system';
        }
        $user = $actor->token->getUser();

        return $user instanceof User ? $user->getUserIdentifier() : null;
    }

    private function setAnswerProcessed(Actor $actor, CustomFormAnswer $answer, bool $processed): CustomFormAnswer
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        if ([] === $this->checkProcessAnswer($actor, $answer, $processed)->changes) {
            return $answer;
        }

        return $this->transactionRunner->run(function () use ($actor, $answer, $processed): CustomFormAnswer {
            // A conditional UPDATE: of concurrent calls, only one changes the answer and logs it.
            $changed = $processed
                ? $this->customFormAnswerRepository->markProcessed($answer, $this->processedBy($actor), new \DateTime())
                : $this->customFormAnswerRepository->markUnprocessed($answer);
            $this->manager()->refresh($answer);
            if (!$changed) {
                return $answer;
            }
            // The answer identifier only: its string value is its id.
            $parameters = ['%id%' => $answer->getId()];
            $this->logger->info(
                $processed
                    ? $this->translator->trans('customFormAnswer.%id%.processed', $parameters)
                    : $this->translator->trans('customFormAnswer.%id%.unprocessed', $parameters),
                $actor->logContext($answer),
            );

            return $answer;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not add a field to the custom form
     */
    public function checkCreateField(Actor $actor, CustomForm $customForm, CustomFormFieldInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT, $customForm);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::CREATE, new CustomFormField());

        return $this->planField($customForm, null, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not add a field to the custom form
     * @throws ValidationFailedException when a value is invalid or the explicit name is already used
     */
    public function createField(Actor $actor, CustomForm $customForm, CustomFormFieldInput $input): CustomFormField
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreateField($actor, $customForm, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $customForm, $input): CustomFormField {
            $field = self::applyField(new CustomFormField(), $input);
            $field->setName($this->fieldName($customForm, null, $input));
            // The field position is set on persist.
            $field->setCustomForm($customForm);
            $this->manager()->persist($field);
            $this->manager()->flush();
            $this->logField($actor, 'customFormField.%name%.created', $field);
            $this->purgeHttpCache();

            return $field;
        });
    }

    /**
     * Changing the type of a field that has answer values is a warning, as is removing or renaming a choice that has
     * translated labels: they are kept, but no longer used.
     *
     * @throws AccessDeniedException when the actor may not edit the field
     */
    public function checkUpdateField(Actor $actor, CustomFormField $field, CustomFormFieldInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT, $field);
        $result = $this->planField($field->getCustomForm(), $field, $input);
        $warnings = [];
        if ($input->type !== $field->getType() && ($values = $this->customFormFieldAttributeRepository->countByField($field)) > 0) {
            $warnings[] = $this->translator->trans('custom_form_field.update.type_changed', ['%count%' => $values]);
        }
        $removedChoices = array_diff(self::choiceKeys($field), self::choiceKeys(self::applyField(new CustomFormField(), $input)));
        $unused = 0;
        foreach ($field->getTranslations() as $fieldTranslation) {
            $unused += \count(array_intersect_key($fieldTranslation->getChoiceLabels() ?? [], array_flip($removedChoices)));
        }
        if ($unused > 0) {
            $warnings[] = $this->translator->trans('custom_form_field.update.choice_translations_unused', ['%count%' => $unused]);
        }

        return [] === $warnings ? $result : new CheckResult($result->violations, $result->changes, $warnings);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the field
     * @throws ValidationFailedException when a value is invalid or the explicit name is not the stored one
     */
    public function updateField(Actor $actor, CustomFormField $field, CustomFormFieldInput $input): CustomFormField
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdateField($actor, $field, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $field;
        }

        return $this->transactionRunner->run(function () use ($actor, $field, $input): CustomFormField {
            self::applyField($field, $input)->setName($this->fieldName($field->getCustomForm(), $field, $input));
            $this->manager()->flush();
            $this->logField($actor, 'customFormField.%name%.updated', $field);
            $this->purgeHttpCache();

            return $field;
        });
    }

    /**
     * The answer values of the field and their private attachments are deleted with it: the check counts them as
     * warnings.
     *
     * @throws AccessDeniedException when the actor may not delete the field
     */
    public function checkDeleteField(Actor $actor, CustomFormField $field): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::DELETE, $field);
        $values = $this->customFormFieldAttributeRepository->countByField($field);

        return new CheckResult(changes: [
            self::fieldPath($field).'name' => ['from' => $field->getName(), 'to' => null],
        ], warnings: $values > 0 ? [$this->translator->trans('custom_form_field.delete.values_deleted', [
            '%count%' => $values,
            '%documents%' => $this->customFormFieldAttributeRepository->countDocumentsByField($field),
        ])] : []);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the field
     */
    public function deleteField(Actor $actor, CustomFormField $field): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDeleteField($actor, $field);

        $this->transactionRunner->run(function () use ($actor, $field): void {
            $this->logField($actor, 'customFormField.%name%.deleted', $field);
            $this->purgeHttpCache();
            $customForm = $field->getCustomForm();
            $customForm->getFields()->removeElement($field);
            // A field later created with the same name must not inherit the CRM mapping.
            $mapping = $customForm->getWebhookFieldMapping();
            if (null !== $mapping && \array_key_exists($field->getName(), $mapping)) {
                unset($mapping[$field->getName()]);
                $customForm->setWebhookFieldMapping($mapping);
            }
            $this->manager()->remove($field);
            $this->manager()->flush();
        });
    }

    /**
     * The export is logged with the number of answers; rows are read one by one while iterated.
     *
     * @return array{list<string>, iterable<array<string, mixed>>} the column headers, and one row per answer, latest
     *                                                             first
     *
     * @throws AccessDeniedException when the actor may not export the answers of the custom form
     */
    public function exportAnswers(Actor $actor, CustomForm $customForm): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormAnswerVoter::EXPORT_ANSWERS, $customForm);
        $this->logger->info($this->translator->trans('custom_form.%name%.answers_exported', [
            '%name%' => $customForm->getName(),
            '%count%' => $this->customFormAnswerRepository->countByCustomForm($customForm),
        ]), $actor->logContext($customForm));

        // The answer language is the last column, once the custom form is translated.
        $withLocale = $customForm->isTranslated();
        $rows = function () use ($customForm, $withLocale): \Generator {
            foreach ($this->customFormAnswerRepository->findForExport($customForm) as $answer) {
                $row = $this->answerSerializer->toSimpleArray($answer);
                if ($withLocale) {
                    $row['locale'] = $answer->getLocale();
                }
                yield $row;
            }
        };
        $headers = ['ip', 'submitted.date', ...array_values(CustomFormAnswerSerializer::fieldColumns($customForm))];

        return [$withLocale ? [...$headers, 'locale'] : $headers, $rows()];
    }

    /**
     * The reference of a placement before or after must be another field of the same custom form. A group name is
     * checked as the field one.
     *
     * @throws AccessDeniedException when the actor may not edit the custom form
     */
    public function checkMoveField(Actor $actor, CustomFormField $field, PositionPlacement $placement, ?string $groupName = null): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT, $field->getCustomForm());
        $violations = new ConstraintViolationList();
        $reference = $placement->reference;
        if (
            \in_array($placement->position, [PositionPlacement::BEFORE, PositionPlacement::AFTER], true)
            && (!$reference instanceof CustomFormField || $reference->getId() === $field->getId() || $reference->getCustomForm()->getId() !== $field->getCustomForm()->getId())
        ) {
            $violations->add($this->violation('The reference must be another field of the same custom form.', $field, 'position'));
        }
        $changes = [
            self::fieldPath($field).'position' => ['from' => $field->getPosition(), 'to' => $placement->resolvePosition()],
        ];
        if (null !== $groupName) {
            $copy = (new CustomFormField())->setGroupName(CustomFormFieldTranslationInput::clean($groupName));
            $violations->addAll($this->validator->validateProperty($copy, 'groupName'));
            if ($copy->getGroupName() !== $field->getGroupName()) {
                $changes[self::fieldPath($field).'groupName'] = ['from' => $field->getGroupName(), 'to' => $copy->getGroupName()];
            }
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * Positions of the custom form fields are renumbered from 1. A group name moves the field to that group, an empty
     * one out of any group; null keeps its group.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the custom form
     * @throws ValidationFailedException when the reference is not another field of the same custom form, or the group
     *                                   name is too long
     */
    public function moveField(Actor $actor, CustomFormField $field, PositionPlacement $placement, ?string $groupName = null): CustomFormField
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkMoveField($actor, $field, $placement, $groupName)->throwIfInvalid($placement);

        return $this->transactionRunner->run(function () use ($actor, $field, $placement, $groupName): CustomFormField {
            $field->setPosition($placement->resolvePosition());
            if (null !== $groupName) {
                $field->setGroupName(CustomFormFieldTranslationInput::clean($groupName));
            }
            $this->manager()->flush();
            (new CustomFormHandler($this->manager()))->setCustomForm($field->getCustomForm())->cleanFieldsPositions();
            $this->logField($actor, 'customFormField.%name%.updated', $field);
            $this->purgeHttpCache();

            return $field;
        });
    }

    /**
     * Choice labels are keyed by a choice of the field, and stay distinct. Stored labels of choices that no longer exist
     * are a warning: saving removes them.
     *
     * @throws AccessDeniedException when the actor may not edit the field
     */
    public function checkFieldTranslation(Actor $actor, CustomFormField $field, TranslationInterface $translation, CustomFormFieldTranslationInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT, $field);
        $values = $input->normalized();
        $violations = $this->translationViolations($translation, $input, $values);
        $choices = self::choiceKeys($field);
        $labels = [];
        foreach ($choices as $choice) {
            $labels[$choice] = $values->choiceLabels[$choice] ?? $choice;
        }
        foreach ($values->choiceLabels as $choice => $label) {
            $choice = (string) $choice;
            if (!\in_array($choice, $choices, true)) {
                $violations->add($this->violation('This field was not expected.', $input, sprintf('choiceLabels[%s]', $choice)));
            } elseif (\count(array_keys($labels, $label, true)) > 1) {
                // Choices are rendered as label => key: two equal labels would hide one choice.
                $violations->add($this->violation('This value is already used.', $input, sprintf('choiceLabels[%s]', $choice)));
            }
        }

        $stored = $field->getTranslationFor($translation);
        $orphans = array_diff(array_map(strval(...), array_keys($stored?->getChoiceLabels() ?? [])), $choices);

        return new CheckResult($violations, self::translationChanges(
            sprintf('%stranslations/%s/', self::fieldPath($field), $translation->getLocale()),
            [
                'label' => [$stored?->getLabel(), $values->label],
                'description' => [$stored?->getDescription(), $values->description],
                'placeholder' => [$stored?->getPlaceholder(), $values->placeholder],
                'choiceLabels' => [$stored?->getChoiceLabels(), $values->choiceLabels ?: null],
            ],
        ), [] !== $orphans ? [$this->translator->trans('custom_form_field.translation.choice_labels_removed', ['%count%' => \count($orphans)])] : []);
    }

    /**
     * Creates the translation when missing; returns null when the input has no value, as the translation is deleted.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the field
     * @throws ValidationFailedException when the translation is the default one, or a value is invalid
     */
    public function updateFieldTranslation(Actor $actor, CustomFormField $field, TranslationInterface $translation, CustomFormFieldTranslationInput $input): ?CustomFormFieldTranslation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkFieldTranslation($actor, $field, $translation, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $field->getTranslationFor($translation);
        }

        return $this->transactionRunner->run(function () use ($actor, $field, $translation, $input): ?CustomFormFieldTranslation {
            $values = $input->normalized();
            $fieldTranslation = $field->getTranslationFor($translation);
            if ($values->isEmpty()) {
                if (null !== $fieldTranslation) {
                    $field->getTranslations()->removeElement($fieldTranslation);
                    $this->manager()->remove($fieldTranslation);
                }
                $fieldTranslation = null;
            } else {
                if (null === $fieldTranslation) {
                    $fieldTranslation = new CustomFormFieldTranslation($field, $translation);
                    $this->manager()->persist($fieldTranslation);
                }
                $fieldTranslation->setLabel($values->label)
                    ->setDescription($values->description)
                    ->setPlaceholder($values->placeholder)
                    ->setChoiceLabels(CustomFormFieldTranslationInput::cleanMap($values->choiceLabels) ?: null);
            }
            $this->manager()->flush();
            $this->logField($actor, 'customFormField.%name%.updated', $field);
            $this->purgeHttpCache();

            return $fieldTranslation;
        });
    }

    /**
     * Once committed, and once per transaction: a concurrent request would otherwise cache the replaced custom form.
     */
    private function purgeHttpCache(): void
    {
        $this->deferredEffects->afterCommit(fn () => $this->eventDispatcher->dispatch(new CachePurgeRequestEvent()), CachePurgeRequestEvent::class, httpPurge: true);
    }

    /**
     * Values of the default translation are the custom form and field own values.
     */
    private function translationViolations(TranslationInterface $translation, object $input, object $values): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        if ($translation->isDefaultTranslation()) {
            $violations->add($this->violation('The default translation is edited on the custom form itself.', $input, 'translation'));
        }
        // Constraints are checked on trimmed values, and reported on the given input.
        foreach ($this->validator->validate($values) as $violation) {
            $violations->add(new ConstraintViolation(
                $violation->getMessage(),
                $violation->getMessageTemplate(),
                $violation->getParameters(),
                $input,
                $violation->getPropertyPath(),
                $violation->getInvalidValue(),
                $violation->getPlural(),
                $violation->getCode(),
            ));
        }

        return $violations;
    }

    /**
     * @param array<string, array{mixed, mixed}> $values from and to, by property
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private static function translationChanges(string $path, array $values): array
    {
        $changes = [];
        foreach ($values as $property => [$from, $to]) {
            if ($from !== $to) {
                $changes[$path.$property] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }

    /**
     * @return list<string> the choices answers store; only single and multiple choice fields have some
     */
    private static function choiceKeys(CustomFormField $field): array
    {
        return \in_array($field->getType(), [FieldType::ENUM_T, FieldType::MULTIPLE_T], true) ? array_values($field->getDefaultValuesAsArray()) : [];
    }

    private function planField(CustomForm $customForm, ?CustomFormField $field, CustomFormFieldInput $input): CheckResult
    {
        // Property constraints of the field entity are checked on a detached copy.
        $copy = self::applyField(new CustomFormField(), $input);
        $violations = new ConstraintViolationList();
        foreach (['label', 'placeholder', 'groupName', 'autocomplete'] as $property) {
            $violations->addAll($this->validator->validateProperty($copy, $property));
        }
        if (!\in_array($input->type, CustomFormField::$availableTypes, true)) {
            $violations->add($this->violation('The value you selected is not a valid choice.', $input, 'type'));
        }
        // Answers are exported by label: two fields of a custom form never share one.
        foreach ($customForm->getFields() as $other) {
            if ($other !== $field && $other->getLabel() === $input->label) {
                $violations->add($this->violation('This value is already used.', $input, 'label'));
                break;
            }
        }
        $name = $this->fieldName($customForm, $field, $input);
        if (('' === $name && (null !== $input->name || '' !== trim($input->label))) || mb_strlen($name) > 250) {
            $violations->add($this->violation('This value is not valid.', $input, null !== $input->name ? 'name' : 'label'));
        } elseif (null !== $field && $name !== $field->getName()) {
            // Frozen once saved: the name keys the webhook field mapping and the answers submitted by front-ends.
            $violations->add($this->violation('This value is not valid.', $input, 'name'));
        } elseif (null !== $input->name && null === $field && \in_array($name, $customForm->getFieldsNames(), true)) {
            $violations->add($this->violation('This value is already used.', $input, 'name'));
        }

        $from = null !== $field ? self::fieldValues($field) : [];
        $changes = CheckResult::diff(self::fieldPath($field), $from, [...self::fieldValues($copy), 'name' => $name]);
        if (null !== $field) {
            // Checked when changed only: a value stored before its constraint existed (e.g. a type no longer offered
            // or a label shared by two fields) never blocks other edits.
            $changed = new ConstraintViolationList();
            foreach ($violations as $violation) {
                if (isset($changes[self::fieldPath($field).$violation->getPropertyPath()])) {
                    $changed->add($violation);
                }
            }
            $violations = $changed;
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * The name of the field: the explicit one, the stored one on edition, or the label with a numeric suffix when
     * another field of the custom form has it.
     */
    private function fieldName(CustomForm $customForm, ?CustomFormField $field, CustomFormFieldInput $input): string
    {
        if (null !== $input->name) {
            return (new CustomFormField())->setName($input->name)->getName();
        }
        if (null !== $field) {
            return $field->getName();
        }
        $name = (new CustomFormField())->setName($input->label)->getName();
        $taken = $customForm->getFieldsNames();
        for ($i = 2, $candidate = $name; \in_array($candidate, $taken, true); ++$i) {
            // Names are variablized: "email_2" is stored as "email2".
            $candidate = (new CustomFormField())->setName($name.'_'.$i)->getName();
        }

        return $candidate;
    }

    private static function applyField(CustomFormField $field, CustomFormFieldInput $input): CustomFormField
    {
        return $field->setLabel($input->label)
            ->setDescription($input->description)
            ->setPlaceholder($input->placeholder)
            ->setType($input->type)
            ->setRequired($input->required)
            ->setExpanded($input->expanded)
            ->setDefaultValues($input->defaultValues)
            ->setGroupName($input->groupName)
            ->setAutocomplete($input->autocomplete);
    }

    /**
     * @return array<string, mixed> the values compared by a check
     */
    private static function fieldValues(CustomFormField $field): array
    {
        return [
            'name' => $field->getName(),
            'label' => $field->getLabel(),
            'description' => $field->getDescription(),
            'placeholder' => $field->getPlaceholder(),
            'type' => $field->getType()->value,
            'required' => $field->isRequired(),
            'expanded' => $field->isExpanded(),
            'defaultValues' => $field->getDefaultValues(),
            'groupName' => $field->getGroupName(),
            'autocomplete' => $field->getAutocomplete(),
        ];
    }

    private static function fieldPath(?CustomFormField $field): string
    {
        return sprintf('custom_form_fields/%s/', $field?->getId() ?? 'new');
    }

    private function logField(Actor $actor, string $message, CustomFormField $field): void
    {
        $this->logger->info($this->translator->trans($message, ['%name%' => $field->getName()]), $actor->logContext($field));
    }

    private function plan(Actor $actor, ?CustomForm $customForm, CustomFormInput $input): CheckResult
    {
        $copy = self::apply(new CustomForm(), $input);
        if (null === $customForm) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT, $customForm);
            $copy->setName($customForm->getName());
        }
        if ($input->retentionTime?->value !== $customForm?->getRetentionTime()) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::EDIT_RETENTION, $customForm ?? $copy);
        }

        $from = null !== $customForm ? self::values($customForm) : [];
        $changes = CheckResult::diff(self::path($customForm), $from, self::values($copy));

        $violations = new ConstraintViolationList();
        foreach ([
            ...UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $customForm),
            ...$this->validator->validate($input),
        ] as $violation) {
            // Checked when changed only: a value stored before its constraint existed (e.g. a notification email
            // list or a color saved by an earlier version) never blocks other edits.
            if (null === $customForm || isset($changes[self::path($customForm).$violation->getPropertyPath()])) {
                $violations->add($violation);
            }
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * Sets the values of the input; the technical name follows the display name until the custom form is saved.
     */
    private static function apply(CustomForm $customForm, CustomFormInput $input): CustomForm
    {
        return $customForm->setDisplayName($input->displayName)
            ->setDescription($input->description)
            ->setEmail($input->email)
            ->setRetentionTime($input->retentionTime?->value)
            ->setOpen($input->open)
            ->setCloseDate($input->closeDate)
            ->setColor($input->color)
            ->setSuccessMessage(CustomFormFieldTranslationInput::clean($input->successMessage))
            ->setConfirmationEmailSubject(CustomFormFieldTranslationInput::clean($input->confirmationEmailSubject));
    }

    /**
     * @return array<string, mixed> the values compared by a check
     */
    private static function values(CustomForm $customForm): array
    {
        return [
            'name' => $customForm->getName(),
            'displayName' => $customForm->getDisplayName(),
            'description' => $customForm->getDescription(),
            'email' => $customForm->getEmail(),
            'retentionTime' => $customForm->getRetentionTime(),
            'open' => $customForm->isOpen(),
            'closeDate' => $customForm->getCloseDate()?->format(\DateTimeInterface::ATOM),
            'color' => $customForm->getColor(),
            'successMessage' => $customForm->getSuccessMessage(),
            'confirmationEmailSubject' => $customForm->getConfirmationEmailSubject(),
        ];
    }

    private static function path(?CustomForm $customForm): string
    {
        return sprintf('custom_forms/%s/', $customForm?->getId() ?? 'new');
    }

    private function violation(string $message, object $root, string $path): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $root, $path, null);
    }

    private function log(Actor $actor, string $message, CustomForm $customForm): void
    {
        $this->logger->info($this->translator->trans($message, [
            '%item%' => $customForm->getName(),
            '%namespace%' => $this->translator->trans('custom-form'),
        ]), $actor->logContext($customForm));
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(CustomForm::class)
            ?? throw new \LogicException('No entity manager for custom forms.');
    }
}
