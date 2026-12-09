<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Attribute;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroupTranslation;
use RZ\Roadiz\CoreBundle\Entity\AttributeTranslation;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Model\AttributeGroupTranslationInterface;
use RZ\Roadiz\CoreBundle\Model\AttributeTranslationInterface;
use RZ\Roadiz\CoreBundle\Repository\AttributeGroupTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\AttributeValueRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, edits and deletes attributes (their translations and documents included) and attribute groups, on behalf
 * of an actor. The attribute values of a node are managed by NodeAttributeManager.
 *
 * Votes AttributeVoter: CREATE on the new attribute or group, EDIT, DELETE (ROLE_ACCESS_ATTRIBUTES_DELETE for an
 * attribute), READ on a newly given group, and DocumentVoter::ATTACH on each added document (documents already linked
 * are kept without any vote). Values are validated on a detached copy: a code, a canonical name, a translation of the
 * attribute or the group, and a translated group name are unique. Changes are saved in one transaction; no event is
 * dispatched. Deleting an attribute deletes its node values; deleting a group keeps its attributes, without group.
 */
final readonly class AttributeManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private AttributeValueRepository $attributeValueRepository,
        private AttributeGroupTranslationRepository $attributeGroupTranslationRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the attribute, read its group or attach a document
     */
    public function checkCreate(Actor $actor, AttributeInput $input): CheckResult
    {
        return $this->plan($actor, null, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the attribute, read its group or attach a
     *                                   document
     * @throws ValidationFailedException when a value is invalid or the code is already used
     */
    public function create(Actor $actor, AttributeInput $input): Attribute
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreate($actor, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $input): Attribute {
            $attribute = self::apply(new Attribute(), $input);
            $this->manager()->persist($attribute);
            $this->manager()->flush();
            $this->log($actor, '%namespace%.%item%.was_created', 'attribute', $attribute->getCode(), $attribute);

            return $attribute;
        });
    }

    /**
     * Changing the type of an attribute holding node values is a warning: the values are kept as entered.
     *
     * @throws AccessDeniedException when the actor may not edit the attribute, read its new group or attach an added
     *                               document
     */
    public function checkUpdate(Actor $actor, Attribute $attribute, AttributeInput $input): CheckResult
    {
        return $this->plan($actor, $attribute, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the attribute, read its new group or attach an
     *                                   added document
     * @throws ValidationFailedException when a value is invalid or the code is already used
     */
    public function update(Actor $actor, Attribute $attribute, AttributeInput $input): Attribute
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdate($actor, $attribute, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $attribute;
        }

        return $this->transactionRunner->run(function () use ($actor, $attribute, $input): Attribute {
            self::apply($attribute, $input);
            $this->log($actor, '%namespace%.%item%.was_updated', 'attribute', $attribute->getCode(), $attribute);

            return $attribute;
        });
    }

    /**
     * The node values of the attribute are deleted with it: the check counts them as a warning.
     *
     * @throws AccessDeniedException when the actor may not delete the attribute
     */
    public function checkDelete(Actor $actor, Attribute $attribute): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, AttributeVoter::DELETE, $attribute);
        $counts = $this->attributeValueRepository->countByAttribute($attribute);

        return new CheckResult(changes: [
            self::path($attribute).'code' => ['from' => $attribute->getCode(), 'to' => null],
        ], warnings: $counts['values'] > 0 ? [$this->translator->trans('attribute.delete.values_deleted', [
            '%values%' => $counts['values'],
            '%nodes%' => $counts['nodes'],
        ])] : []);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the attribute
     */
    public function delete(Actor $actor, Attribute $attribute): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $attribute);

        $this->transactionRunner->run(function () use ($actor, $attribute): void {
            $this->log($actor, '%namespace%.%item%.was_deleted', 'attribute', $attribute->getCode(), $attribute);
            $this->manager()->remove($attribute);
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not create the group
     */
    public function checkCreateGroup(Actor $actor, AttributeGroupInput $input): CheckResult
    {
        return $this->planGroup($actor, null, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the group
     * @throws ValidationFailedException when a value is invalid, or the canonical name or a translated name is
     *                                   already used
     */
    public function createGroup(Actor $actor, AttributeGroupInput $input): AttributeGroup
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreateGroup($actor, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $input): AttributeGroup {
            $group = self::applyGroup(new AttributeGroup(), $input);
            $this->manager()->persist($group);
            $this->manager()->flush();
            $this->log($actor, '%namespace%.%item%.was_created', 'attribute_group', (string) $group->getName(), $group);

            return $group;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the group
     */
    public function checkUpdateGroup(Actor $actor, AttributeGroup $group, AttributeGroupInput $input): CheckResult
    {
        return $this->planGroup($actor, $group, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the group
     * @throws ValidationFailedException when a value is invalid, or the canonical name or a translated name is
     *                                   already used
     */
    public function updateGroup(Actor $actor, AttributeGroup $group, AttributeGroupInput $input): AttributeGroup
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdateGroup($actor, $group, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $group;
        }

        return $this->transactionRunner->run(function () use ($actor, $group, $input): AttributeGroup {
            self::applyGroup($group, $input);
            $this->log($actor, '%namespace%.%item%.was_updated', 'attribute_group', (string) $group->getName(), $group);

            return $group;
        });
    }

    /**
     * The attributes of the group are kept, without group: the check counts them as a warning.
     *
     * @throws AccessDeniedException when the actor may not delete the group
     */
    public function checkDeleteGroup(Actor $actor, AttributeGroup $group): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, AttributeVoter::DELETE, $group);
        $count = $group->getAttributes()->count();

        return new CheckResult(changes: [
            self::groupPath($group).'canonicalName' => ['from' => $group->getCanonicalName(), 'to' => null],
        ], warnings: $count > 0 ? [$this->translator->trans('attribute_group.delete.attributes_kept', ['%count%' => $count])] : []);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the group
     */
    public function deleteGroup(Actor $actor, AttributeGroup $group): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDeleteGroup($actor, $group);

        $this->transactionRunner->run(function () use ($actor, $group): void {
            foreach ($group->getAttributes() as $attribute) {
                $attribute->setGroup(null);
            }
            $this->log($actor, '%namespace%.%item%.was_deleted', 'attribute_group', (string) $group->getName(), $group);
            $this->manager()->remove($group);
        });
    }

    private function plan(Actor $actor, ?Attribute $attribute, AttributeInput $input): CheckResult
    {
        $copy = self::apply(new Attribute(), $input);
        if (null === $attribute) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, AttributeVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, AttributeVoter::EDIT, $attribute);
        }
        if (null !== $input->group && $input->group !== $attribute?->getGroup()) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, AttributeVoter::READ, $input->group);
        }
        $documents = null !== $attribute ? self::documents($attribute) : [];
        foreach ($input->documents as $document) {
            if (!\in_array($document, $documents, true)) {
                $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::ATTACH, $document);
            }
        }

        $violations = UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $attribute);
        $violations->addAll($this->validator->validate($input));
        foreach (self::duplicateTranslations($input->translations) as $i) {
            $violations->add(self::alreadyUsed($input, sprintf('translations[%d].translation', $i)));
        }

        $from = null !== $attribute ? self::values($attribute) : [];
        $to = self::values($copy);
        $changes = [];
        foreach (array_keys([...$from, ...$to]) as $field) {
            if (($from[$field] ?? null) !== ($to[$field] ?? null)) {
                $changes[self::path($attribute).$field] = ['from' => $from[$field] ?? null, 'to' => $to[$field] ?? null];
            }
        }
        $warnings = [];
        if (null !== $attribute && $attribute->getType() !== $input->type) {
            $count = $this->attributeValueRepository->countByAttribute($attribute)['values'];
            if ($count > 0) {
                $warnings[] = $this->translator->trans('attribute.update.type_changed_with_values', ['%count%' => $count]);
            }
        }

        return new CheckResult($violations, $changes, $warnings);
    }

    private function planGroup(Actor $actor, ?AttributeGroup $group, AttributeGroupInput $input): CheckResult
    {
        $copy = self::applyGroup(new AttributeGroup(), $input);
        if (null === $group) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, AttributeVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, AttributeVoter::EDIT, $group);
        }

        $violations = UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $group);
        $violations->addAll($this->validator->validate($input));
        foreach (self::duplicateTranslations($input->translations) as $i) {
            $violations->add(self::alreadyUsed($input, sprintf('translations[%d].translation', $i)));
        }
        foreach ($input->translations as $i => $translationInput) {
            if (null === $translationInput->translation) {
                continue;
            }
            // The database compares translated names as its collation does, case and accents ignored.
            $stored = $this->attributeGroupTranslationRepository->findOneBy([
                'name' => $translationInput->name,
                'translation' => $translationInput->translation,
            ]);
            if (null !== $stored && (null === $group || $stored->getAttributeGroup() !== $group)) {
                $violations->add(self::alreadyUsed($input, sprintf('translations[%d].name', $i)));
            }
        }

        $from = null !== $group ? self::groupValues($group) : [];
        $to = self::groupValues($copy);
        $changes = [];
        foreach (array_keys([...$from, ...$to]) as $field) {
            if (($from[$field] ?? null) !== ($to[$field] ?? null)) {
                $changes[self::groupPath($group).$field] = ['from' => $from[$field] ?? null, 'to' => $to[$field] ?? null];
            }
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * Sets the values of the input, updating the translations in place (by translation), creating the missing ones
     * and removing the others; the documents are replaced when they change.
     */
    private static function apply(Attribute $attribute, AttributeInput $input): Attribute
    {
        $attribute->setCode($input->code)
            ->setGroup($input->group)
            ->setColor($input->color)
            ->setType($input->type)
            ->setSearchable($input->searchable)
            ->setWeight($input->weight)
            ->setDefaultRealm($input->defaultRealm);

        $kept = [];
        foreach ($input->translations as $translationInput) {
            if (null === $translationInput->translation) {
                continue;
            }
            $locale = $translationInput->translation->getLocale();
            $attributeTranslation = $attribute->getAttributeTranslations()->findFirst(
                fn (int $key, AttributeTranslationInterface $candidate) => $candidate->getTranslation()?->getLocale() === $locale
            ) ?? (new AttributeTranslation())->setTranslation($translationInput->translation);
            $attributeTranslation->setLabel($translationInput->label)->setOptions($translationInput->options);
            $attribute->addAttributeTranslation($attributeTranslation);
            $kept[] = $attributeTranslation;
        }
        foreach ($attribute->getAttributeTranslations()->toArray() as $attributeTranslation) {
            if (!\in_array($attributeTranslation, $kept, true)) {
                $attribute->removeAttributeTranslation($attributeTranslation);
            }
        }

        if (self::ids(self::documents($attribute)) !== self::ids($input->documents)) {
            $links = $attribute->getAttributeDocuments();
            $links->clear();
            foreach (array_values($input->documents) as $position => $document) {
                $link = new AttributeDocuments($attribute, $document);
                $link->setPosition($position);
                $links->add($link);
            }
        }

        return $attribute;
    }

    private static function applyGroup(AttributeGroup $group, AttributeGroupInput $input): AttributeGroup
    {
        $group->setCanonicalName($input->canonicalName);

        $kept = [];
        foreach ($input->translations as $translationInput) {
            if (null === $translationInput->translation) {
                continue;
            }
            $locale = $translationInput->translation->getLocale();
            $groupTranslation = $group->getAttributeGroupTranslations()->findFirst(
                fn (int $key, AttributeGroupTranslationInterface $candidate) => $candidate->getTranslation()?->getLocale() === $locale
            ) ?? (new AttributeGroupTranslation())->setTranslation($translationInput->translation);
            $groupTranslation->setName($translationInput->name);
            $group->addAttributeGroupTranslation($groupTranslation);
            $kept[] = $groupTranslation;
        }
        foreach ($group->getAttributeGroupTranslations()->toArray() as $groupTranslation) {
            if (!\in_array($groupTranslation, $kept, true)) {
                $group->removeAttributeGroupTranslation($groupTranslation);
            }
        }

        return $group;
    }

    /**
     * @param array<AttributeTranslationInput|AttributeGroupTranslationInput> $translations
     *
     * @return list<int> the indexes of the translations already given before them
     */
    private static function duplicateTranslations(array $translations): array
    {
        $seen = [];
        $duplicates = [];
        foreach ($translations as $i => $translationInput) {
            $locale = $translationInput->translation?->getLocale();
            if (null === $locale) {
                continue;
            }
            if (isset($seen[$locale])) {
                $duplicates[] = (int) $i;
            }
            $seen[$locale] = true;
        }

        return $duplicates;
    }

    private static function alreadyUsed(object $root, string $path): ConstraintViolation
    {
        return new ConstraintViolation('This value is already used.', 'This value is already used.', [], $root, $path, null);
    }

    /**
     * @return array<string, mixed> the values compared by a check, by path
     */
    private static function values(Attribute $attribute): array
    {
        $values = [
            'code' => $attribute->getCode(),
            'group' => $attribute->getGroup()?->getId(),
            'color' => $attribute->getColor(),
            'type' => $attribute->getType(),
            'searchable' => $attribute->isSearchable(),
            'weight' => $attribute->getWeight(),
            'defaultRealm' => $attribute->getDefaultRealm()?->getId(),
            'documents' => self::ids(self::documents($attribute)),
        ];
        foreach ($attribute->getAttributeTranslations() as $attributeTranslation) {
            $locale = $attributeTranslation->getTranslation()?->getLocale();
            $values['translations/'.$locale.'/label'] = $attributeTranslation->getLabel();
            $values['translations/'.$locale.'/options'] = $attributeTranslation->getOptions();
        }

        return $values;
    }

    /**
     * @return array<string, mixed> the values compared by a check, by path
     */
    private static function groupValues(AttributeGroup $group): array
    {
        $values = ['canonicalName' => $group->getCanonicalName()];
        foreach ($group->getAttributeGroupTranslations() as $groupTranslation) {
            $values['translations/'.$groupTranslation->getTranslation()?->getLocale().'/name'] = $groupTranslation->getName();
        }

        return $values;
    }

    /**
     * @return list<Document>
     */
    private static function documents(Attribute $attribute): array
    {
        return array_values($attribute->getDocuments()->toArray());
    }

    /**
     * @param array<Document> $documents
     *
     * @return list<int|string|null>
     */
    private static function ids(array $documents): array
    {
        return array_values(array_map(fn (Document $document) => $document->getId(), $documents));
    }

    private static function path(?Attribute $attribute): string
    {
        return sprintf('attributes/%s/', $attribute?->getId() ?? 'new');
    }

    private static function groupPath(?AttributeGroup $group): string
    {
        return sprintf('attribute_groups/%s/', $group?->getId() ?? 'new');
    }

    private function log(Actor $actor, string $message, string $namespace, string $item, Attribute|AttributeGroup $entity): void
    {
        $context = ['entity' => $entity];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, [
            '%item%' => $item,
            '%namespace%' => $this->translator->trans($namespace),
        ]), $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Attribute::class)
            ?? throw new \LogicException('No entity manager for attributes.');
    }
}
