<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Attribute;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\ImportViolation;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroupTranslation;
use RZ\Roadiz\CoreBundle\Entity\AttributeTranslation;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Form\Constraint\HexadecimalColor;
use RZ\Roadiz\CoreBundle\Model\AttributeGroupTranslationInterface;
use RZ\Roadiz\CoreBundle\Model\AttributeTranslationInterface;
use RZ\Roadiz\CoreBundle\Repository\AttributeGroupRepository;
use RZ\Roadiz\CoreBundle\Repository\AttributeGroupTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\AttributeRepository;
use RZ\Roadiz\CoreBundle\Repository\AttributeValueRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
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
 *
 * Imports and exports attributes with their group and translations (labels and options), in one JSON format: an import
 * votes and validates each attribute and group as create() or update() do, and saves them all or none.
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
        private AttributeRepository $attributeRepository,
        private AttributeGroupRepository $attributeGroupRepository,
        private TranslationRepository $translationRepository,
        private SerializerInterface $serializer,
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

    /**
     * Checks a JSON file of attributes, as export() writes them. An attribute is matched by code and a group by
     * canonical name: a new one is created, an existing one is updated with the values of the file (translations of
     * other locales and documents are kept). Each attribute and group is voted and validated as by create(),
     * update(), createGroup() and updateGroup(); an unknown locale is a violation. Violation paths start with the index
     * of the attribute, e.g. "[2][code]".
     *
     * @throws AccessDeniedException when the actor may not manage attributes, or create or edit one of them
     */
    public function checkImport(Actor $actor, string $json): CheckResult
    {
        return $this->planImport($actor, $json)[0];
    }

    /**
     * Imports every attribute and group of the file in one transaction, or none.
     *
     * @return list<Attribute> the attributes of the file, in its order
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not manage attributes, or create or edit one of them
     * @throws ValidationFailedException when the file, an attribute, a group or a locale is invalid
     */
    public function import(Actor $actor, string $json): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $groupWrites, $plans] = $this->planImport($actor, $json);
        $result->throwIfInvalid(null);

        return $this->transactionRunner->run(function () use ($actor, $groupWrites, $plans): array {
            foreach ($groupWrites as [$stored, $input, $group]) {
                if (null !== $stored) {
                    self::applyGroup($stored, $input);
                } else {
                    $this->manager()->persist($group);
                }
            }
            $attributes = [];
            $written = [];
            foreach ($plans as [$stored, $input, $write]) {
                $attribute = $stored ?? new Attribute();
                if ($write) {
                    self::apply($attribute, $input);
                    $this->manager()->persist($attribute);
                    $written[] = [$stored, $attribute];
                }
                $attributes[] = $attribute;
            }
            $this->manager()->flush();
            foreach ($groupWrites as [$stored, , $group]) {
                $this->log($actor, null === $stored ? '%namespace%.%item%.was_created' : '%namespace%.%item%.was_updated', 'attribute_group', (string) $group->getName(), $group);
            }
            foreach ($written as [$stored, $attribute]) {
                $this->log($actor, null === $stored ? '%namespace%.%item%.was_created' : '%namespace%.%item%.was_updated', 'attribute', $attribute->getCode(), $attribute);
            }

            return $attributes;
        });
    }

    /**
     * Exports every attribute with its group and translations, in the format import() reads.
     *
     * @throws AccessDeniedException when the actor may not manage attributes
     */
    public function export(Actor $actor): string
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_ATTRIBUTES');

        return $this->serializer->serialize($this->attributeRepository->findAll(), 'json', ['groups' => ['attribute:export']]);
    }

    /**
     * @return array{
     *     CheckResult,
     *     list<array{?AttributeGroup, AttributeGroupInput, AttributeGroup}>,
     *     list<array{?Attribute, AttributeInput, bool}>,
     * } the check result, the groups to save (stored group or null, input, group to save), and the attributes of the
     *   file (stored attribute or null, input, whether it is saved)
     */
    private function planImport(Actor $actor, string $json): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_ATTRIBUTES');
        $entries = null;
        $violations = $this->validator->validate($json, [new Assert\NotBlank(), new Assert\Json()]);
        if (0 === $violations->count()) {
            $entries = json_decode($json, true);
            $violations = $this->validator->validate($entries, self::importConstraints());
        }
        if ($violations->count() > 0 || !\is_array($entries)) {
            return [new CheckResult($violations), [], []];
        }
        /** @var list<array{code: string, type?: int, color?: ?string, weight?: ?int, searchable?: ?bool, group?: ?array{canonicalName: string, attributeGroupTranslations?: list<array{name?: ?string, translation: array{locale: string}}>}, attributeTranslations?: list<array{label?: ?string, options?: ?list<string>, translation: array{locale: string}}>}> $entries */
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        $locales = [];
        $translation = function (string $locale, string $path) use (&$locales, $violations): ?TranslationInterface {
            $locales[$locale] ??= $this->translationRepository->findOneByLocale($locale);
            if (null === $locales[$locale]) {
                $violations->add($this->violation(null, 'This value is not valid.', $path, $locale));
            }

            return $locales[$locale];
        };

        // One plan for each group, from its first occurrence.
        $groups = [];
        $groupWrites = [];
        $groupNames = [];
        foreach ($entries as $i => $entry) {
            $data = $entry['group'] ?? null;
            if (null === $data) {
                continue;
            }
            $name = (new AttributeGroup())->setCanonicalName($data['canonicalName'])->getCanonicalName() ?? '';
            if (isset($groups[$name])) {
                continue;
            }
            $stored = '' !== $name ? $this->attributeGroupRepository->findOneBy(['canonicalName' => $name]) : null;
            $input = null !== $stored ? AttributeGroupInput::fromGroup($stored) : new AttributeGroupInput($name);
            foreach ($data['attributeGroupTranslations'] ?? [] as $j => $translationData) {
                $locale = $translationData['translation']['locale'];
                if (!\is_string($translationData['name'] ?? null) || null === $translation($locale, sprintf('[%d][group][attributeGroupTranslations][%d][translation][locale]', $i, $j))) {
                    continue;
                }
                $input->translations = [
                    ...array_filter($input->translations, fn (AttributeGroupTranslationInput $t) => $t->translation?->getLocale() !== $locale),
                    new AttributeGroupTranslationInput($locales[$locale], $translationData['name']),
                ];
            }
            $input->translations = array_values($input->translations);
            // Translated group names are unique by language (only names already stored are checked by planGroup()).
            foreach ($input->translations as $j => $groupTranslation) {
                $key = $groupTranslation->translation?->getLocale().'|'.mb_strtolower($groupTranslation->name);
                if (isset($groupNames[$key])) {
                    $violations->add($this->violation(null, 'This value is already used.', sprintf('[%d][group][attributeGroupTranslations][%d][name]', $i, $j), $groupTranslation->name));
                }
                $groupNames[$key] = true;
            }
            $result = $this->planGroup($actor, $stored, $input);
            self::addImportResult($violations, $changes, $warnings, $result, sprintf('[%d][group]', $i), $i, null === $stored);
            $groups[$name] = $stored ?? self::applyGroup(new AttributeGroup(), $input);
            if (null === $stored || [] !== $result->changes) {
                $groupWrites[] = [$stored, $input, $groups[$name]];
            }
        }

        $codes = [];
        $plans = [];
        foreach ($entries as $i => $entry) {
            $code = (new Attribute())->setCode($entry['code'])->getCode();
            if (isset($codes[$code])) {
                $violations->add($this->violation(null, 'This value is already used.', sprintf('[%d][code]', $i), $entry['code']));
                continue;
            }
            $codes[$code] = true;
            $stored = '' !== $code ? $this->attributeRepository->findOneBy(['code' => $code]) : null;
            $input = null !== $stored ? AttributeInput::fromAttribute($stored) : new AttributeInput($entry['code']);
            $input->type = $entry['type'] ?? $input->type;
            $input->color = \array_key_exists('color', $entry) ? $entry['color'] : $input->color;
            $input->weight = $entry['weight'] ?? $input->weight;
            $input->searchable = $entry['searchable'] ?? $input->searchable;
            if (null !== ($entry['group'] ?? null)) {
                $input->group = $groups[(new AttributeGroup())->setCanonicalName($entry['group']['canonicalName'])->getCanonicalName() ?? ''];
            }
            foreach ($entry['attributeTranslations'] ?? [] as $j => $translationData) {
                $locale = $translationData['translation']['locale'];
                if (!\is_string($translationData['label'] ?? null) || null === $translation($locale, sprintf('[%d][attributeTranslations][%d][translation][locale]', $i, $j))) {
                    continue;
                }
                $kept = array_filter($input->translations, fn (AttributeTranslationInput $t) => $t->translation?->getLocale() !== $locale);
                $previous = array_values(array_diff_key($input->translations, $kept))[0] ?? null;
                $input->translations = [...$kept, new AttributeTranslationInput(
                    $locales[$locale],
                    $translationData['label'],
                    \array_key_exists('options', $translationData) ? $translationData['options'] : $previous?->options,
                )];
            }
            $input->translations = array_values($input->translations);
            $result = $this->plan($actor, $stored, $input);
            self::addImportResult($violations, $changes, $warnings, $result, sprintf('[%d]', $i), $i, null === $stored);
            $plans[] = [$stored, $input, null === $stored || [] !== $result->changes];
        }

        return [new CheckResult($violations, $changes, $warnings), $groupWrites, $plans];
    }

    private static function importConstraints(): Constraint
    {
        $translation = [new Assert\NotNull(), new Assert\Collection(fields: [
            'locale' => [new Assert\Type('string'), new Assert\NotBlank()],
        ], allowExtraFields: true)];

        return new Assert\Sequentially([
            new Assert\NotNull(),
            new Assert\Type('list'),
            new Assert\All([new Assert\NotNull(), new Assert\Collection(fields: [
                'code' => [new Assert\Type('string'), new Assert\NotBlank()],
                'type' => new Assert\Optional(new Assert\Sequentially([new Assert\Type('int'), new Assert\Choice(choices: AttributeInput::TYPES)])),
                'color' => new Assert\Optional(new Assert\Type('string')),
                'weight' => new Assert\Optional(new Assert\Type('int')),
                'searchable' => new Assert\Optional(new Assert\Type('bool')),
                'group' => new Assert\Optional(new Assert\Collection(fields: [
                    'canonicalName' => [new Assert\Type('string'), new Assert\NotBlank()],
                    'attributeGroupTranslations' => new Assert\Optional([new Assert\Type('list'), new Assert\All([new Assert\NotNull(), new Assert\Collection(fields: [
                        'name' => new Assert\Optional(new Assert\Type('string')),
                        'translation' => $translation,
                    ], allowExtraFields: true)])]),
                ], allowExtraFields: true)),
                'attributeTranslations' => new Assert\Optional([new Assert\Type('list'), new Assert\All([new Assert\NotNull(), new Assert\Collection(fields: [
                    'label' => new Assert\Optional(new Assert\Type('string')),
                    'options' => new Assert\Optional([new Assert\Type('list'), new Assert\All(new Assert\Type('string'))]),
                    'translation' => $translation,
                ], allowExtraFields: true)])]),
            ], allowExtraFields: true)]),
        ]);
    }

    /**
     * Adds the violations and changes of the attribute, or group, at index $i of an import: violation paths start
     * with $prefix, and the changes of a new entity are keyed ".../new-$i/...".
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     * @param list<string>                                 $warnings
     */
    private static function addImportResult(ConstraintViolationList $violations, array &$changes, array &$warnings, CheckResult $result, string $prefix, int $i, bool $new): void
    {
        foreach ($result->warnings as $warning) {
            $warnings[] = $prefix.' '.$warning;
        }
        foreach ($result->violations as $violation) {
            $violations->add(ImportViolation::atPath($violation, $prefix));
        }
        foreach ($result->changes as $key => $change) {
            $changes[$new ? str_replace('/new/', sprintf('/new-%d/', $i), $key) : $key] = $change;
        }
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
        // Checked when changed only: a color stored before (e.g. imported) never blocks other edits.
        if (null !== $input->color && $input->color !== $attribute?->getColor()) {
            $violations->addAll($this->validator->startContext()->atPath('color')->validate($input->color, [new HexadecimalColor()])->getViolations());
        }
        foreach (self::duplicateTranslations($input->translations) as $i) {
            $violations->add($this->violation($input, 'This value is already used.', sprintf('translations[%d].translation', $i)));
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
            $violations->add($this->violation($input, 'This value is already used.', sprintf('translations[%d].translation', $i)));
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
                $violations->add($this->violation($input, 'This value is already used.', sprintf('translations[%d].name', $i)));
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

    private function violation(?object $root, string $message, string $path, mixed $invalidValue = null): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $root, $path, $invalidValue);
    }

    /**
     * @return array<string, mixed> the values compared by a check, by path
     */
    private static function values(Attribute $attribute): array
    {
        $values = [
            'code' => $attribute->getCode(),
            'group' => $attribute->getGroup()?->getCanonicalName(),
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
