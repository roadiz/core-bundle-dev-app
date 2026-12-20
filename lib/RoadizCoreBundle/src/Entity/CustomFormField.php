<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Repository\CustomFormFieldRepository;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute as SymfonySerializer;
use Symfony\Component\Validator\Constraints\Choice;

/**
 * CustomFormField entities are used to create CustomForms with
 * custom data structure.
 */
#[ORM\Entity(repositoryClass: CustomFormFieldRepository::class),
    ORM\Table(name: 'custom_form_fields'),
    ORM\UniqueConstraint(columns: ['name', 'custom_form_id']),
    ORM\Index(columns: ['position']),
    ORM\Index(columns: ['group_name']),
    ORM\Index(columns: ['type']),
    ORM\Index(columns: ['custom_form_id', 'position'], name: 'cfield_customform_position'),
    ORM\HasLifecycleCallbacks,
    UniqueEntity(fields: ['name', 'customForm']),
    UniqueEntity(fields: ['label', 'customForm'])]
class CustomFormField extends AbstractField implements \Stringable
{
    /**
     * @var array<int, FieldType>
     */
    public static array $availableTypes = [
        FieldType::BOOLEAN_T,
        FieldType::COUNTRY_T,
        FieldType::DATETIME_T,
        FieldType::DATE_T,
        FieldType::DECIMAL_T,
        FieldType::DOCUMENTS_T,
        FieldType::EMAIL_T,
        FieldType::ENUM_T,
        FieldType::INTEGER_T,
        FieldType::MARKDOWN_T,
        FieldType::MULTIPLE_T,
        FieldType::STRING_T,
        FieldType::TEXT_T,
    ];

    #[ORM\ManyToOne(targetEntity: CustomForm::class, inversedBy: 'fields'),
        ORM\JoinColumn(name: 'custom_form_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE'),
        SymfonySerializer\Ignore]
    private CustomForm $customForm;

    /**
     * @var Collection<int, CustomFormFieldAttribute>
     */
    #[ORM\OneToMany(mappedBy: 'customFormField', targetEntity: CustomFormFieldAttribute::class),
        SymfonySerializer\Ignore]
    private Collection $customFormFieldAttributes;

    /**
     * @var Collection<int, CustomFormFieldTranslation>
     */
    #[ORM\OneToMany(
        mappedBy: 'customFormField',
        targetEntity: CustomFormFieldTranslation::class,
        cascade: ['ALL'],
        orphanRemoval: true
    ),
        SymfonySerializer\Ignore]
    private Collection $translations;

    #[ORM\Column(name: 'field_required', type: 'boolean', nullable: false, options: ['default' => false]),
        SymfonySerializer\Groups(['custom_form'])]
    private bool $required = false;

    /**
     * @var string|null https://developer.mozilla.org/fr/docs/Web/HTML/Attributes/autocomplete
     */
    #[ORM\Column(name: 'autocomplete', type: 'string', length: 18, nullable: true),
        SymfonySerializer\Groups(['custom_form']),
        Choice([
            'off',
            'name',
            'honorific-prefix',
            'honorific-suffix',
            'given-name',
            'additional-name',
            'family-name',
            'nickname',
            'email',
            'username',
            'organization-title',
            'organization',
            'street-address',
            'country',
            'country-name',
            'postal-code',
            'bday',
            'bday-day',
            'bday-month',
            'bday-year',
            'sex',
            'tel',
            'tel-national',
            'url',
            'photo',
        ])]
    private ?string $autocomplete = null;

    public function __construct()
    {
        parent::__construct();
        $this->customFormFieldAttributes = new ArrayCollection();
        $this->translations = new ArrayCollection();
    }

    /**
     * The technical name follows the label only until the field is saved: then it is fixed, as answers, exports and
     * webhook mappings refer to it. Rename it explicitly with setName().
     *
     * @param string $label
     *
     * @return $this
     */
    #[\Override]
    public function setLabel($label): static
    {
        parent::setLabel($label);
        if (null === $this->id) {
            $this->setName($label);
        }

        return $this;
    }

    /**
     * False for a new field not attached to a custom form yet.
     */
    public function hasCustomForm(): bool
    {
        return isset($this->customForm);
    }

    public function getCustomForm(): CustomForm
    {
        return $this->customForm;
    }

    public function setCustomForm(CustomForm $customForm): CustomFormField
    {
        $this->customForm = $customForm;
        $this->customForm->addField($this);

        return $this;
    }

    public function getCustomFormFieldAttribute(): Collection
    {
        return $this->customFormFieldAttributes;
    }

    /**
     * @return bool $isRequired
     */
    public function isRequired(): bool
    {
        return $this->required;
    }

    /**
     * @return $this
     */
    public function setRequired(bool $required): static
    {
        $this->required = $required;

        return $this;
    }

    public function getAutocomplete(): ?string
    {
        return $this->autocomplete;
    }

    public function setAutocomplete(?string $autocomplete): CustomFormField
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    public function getOneLineSummary(): string
    {
        return $this->getId().' — '.$this->getName().' — '.$this->getLabel().PHP_EOL;
    }

    #[\Override]
    public function __toString(): string
    {
        return (string) $this->getId();
    }

    /**
     * CustomFormField should use a comma separated string to store default values. For simplicity.
     */
    #[\Override]
    public function getDefaultValuesAsArray(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $this->defaultValues ?? ''))));
    }

    /**
     * Values in non-default translations. The field's own values hold the default translation.
     *
     * @return Collection<int, CustomFormFieldTranslation>
     */
    public function getTranslations(): Collection
    {
        return $this->translations;
    }

    /**
     * Never reads the translations collection for the default translation, nor without translation.
     */
    public function getTranslationFor(?TranslationInterface $translation): ?CustomFormFieldTranslation
    {
        if (null === $translation || $translation->isDefaultTranslation()) {
            return null;
        }

        return $this->translations->findFirst(
            fn (int $key, CustomFormFieldTranslation $fieldTranslation) => $fieldTranslation->getTranslation()->getLocale() === $translation->getLocale()
        );
    }

    public function getLabelFor(?TranslationInterface $translation): string
    {
        return self::filled($this->getTranslationFor($translation)?->getLabel()) ?? $this->getLabel();
    }

    public function getDescriptionFor(?TranslationInterface $translation): ?string
    {
        return self::filled($this->getTranslationFor($translation)?->getDescription()) ?? $this->getDescription();
    }

    public function getPlaceholderFor(?TranslationInterface $translation): ?string
    {
        return self::filled($this->getTranslationFor($translation)?->getPlaceholder()) ?? $this->getPlaceholder();
    }

    /**
     * Choices as label => key, in the default values order. The key is the default translation choice, which answers
     * store whatever the submission translation; labels of unknown keys are ignored. When two translated labels collide,
     * the default translation choices are used, so that no choice is lost.
     *
     * @return array<array-key, string>
     */
    public function getChoicesFor(?TranslationInterface $translation): array
    {
        $keys = $this->getDefaultValuesAsArray();
        $labels = $this->getTranslationFor($translation)?->getChoiceLabels() ?? [];
        $choices = [];
        foreach ($keys as $key) {
            $label = self::filled($labels[$key] ?? null) ?? $key;
            if (isset($choices[$label])) {
                return array_combine($keys, $keys);
            }
            $choices[$label] = $key;
        }

        return $choices;
    }

    /**
     * An empty translated value falls back to the default translation one.
     */
    private static function filled(?string $value): ?string
    {
        return null === $value || '' === $value ? null : $value;
    }

    public function __clone()
    {
        if ($this->id) {
            $this->id = null;
            $this->customFormFieldAttributes = new ArrayCollection();
            $translations = $this->translations;
            $this->translations = new ArrayCollection();
            foreach ($translations as $translation) {
                (clone $translation)->setCustomFormField($this);
            }
        }
    }
}
