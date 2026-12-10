<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\Core\AbstractEntities\SequentialIdTrait;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Repository\CustomFormFieldTranslationRepository;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Custom form field values in a non-default translation. Every column is optional: an empty value falls back to the
 * field's own value, which holds the default translation.
 */
#[ORM\Entity(repositoryClass: CustomFormFieldTranslationRepository::class),
    ORM\Table(name: 'custom_form_field_translations'),
    ORM\UniqueConstraint(name: 'cffield_translation_unique', columns: ['custom_form_field_id', 'translation_id']),
    UniqueEntity(fields: ['customFormField', 'translation'])]
class CustomFormFieldTranslation implements PersistableInterface
{
    use SequentialIdTrait;

    #[ORM\ManyToOne(targetEntity: CustomFormField::class, inversedBy: 'translations'),
        ORM\JoinColumn(name: 'custom_form_field_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private CustomFormField $customFormField;

    #[ORM\Column(type: 'string', length: 250, nullable: true),
        Assert\Length(max: 250)]
    private ?string $label = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: 'string', length: 250, nullable: true),
        Assert\Length(max: 250)]
    private ?string $placeholder = null;

    /**
     * @var array<string, string>|null labels keyed by the default translation choice, which answers store
     */
    #[ORM\Column(name: 'choice_labels', type: 'json', nullable: true)]
    private ?array $choiceLabels = null;

    public function __construct(CustomFormField $customFormField, #[ORM\ManyToOne(targetEntity: Translation::class),
        ORM\JoinColumn(name: 'translation_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private TranslationInterface $translation)
    {
        $this->setCustomFormField($customFormField);
    }

    public function getCustomFormField(): CustomFormField
    {
        return $this->customFormField;
    }

    /**
     * @return $this
     */
    public function setCustomFormField(CustomFormField $customFormField): static
    {
        $this->customFormField = $customFormField;
        if (!$customFormField->getTranslations()->contains($this)) {
            $customFormField->getTranslations()->add($this);
        }

        return $this;
    }

    public function getTranslation(): TranslationInterface
    {
        return $this->translation;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    /**
     * @return $this
     */
    public function setLabel(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * @return $this
     */
    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder;
    }

    /**
     * @return $this
     */
    public function setPlaceholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /**
     * @return array<string, string>|null
     */
    public function getChoiceLabels(): ?array
    {
        return $this->choiceLabels;
    }

    /**
     * @param array<string, string>|null $choiceLabels
     *
     * @return $this
     */
    public function setChoiceLabels(?array $choiceLabels): static
    {
        $this->choiceLabels = $choiceLabels;

        return $this;
    }

    public function __clone()
    {
        $this->id = null;
    }
}
