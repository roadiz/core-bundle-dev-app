<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\Core\AbstractEntities\SequentialIdTrait;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Repository\CustomFormTranslationRepository;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Custom form values in a non-default translation. Every column is optional: an empty value falls back to the
 * custom form's own value, which holds the default translation.
 */
#[ORM\Entity(repositoryClass: CustomFormTranslationRepository::class),
    ORM\Table(name: 'custom_form_translations'),
    ORM\UniqueConstraint(name: 'cform_translation_unique', columns: ['custom_form_id', 'translation_id']),
    UniqueEntity(fields: ['customForm', 'translation'])]
class CustomFormTranslation implements PersistableInterface
{
    use SequentialIdTrait;

    #[ORM\ManyToOne(targetEntity: CustomForm::class, inversedBy: 'translations'),
        ORM\JoinColumn(name: 'custom_form_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private CustomForm $customForm;

    #[ORM\Column(name: 'display_name', type: 'string', length: 250, nullable: true),
        Assert\Length(max: 250)]
    private ?string $displayName = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    /**
     * Notification recipients for answers submitted in this translation.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $email = null;

    #[ORM\Column(name: 'success_message', type: 'text', nullable: true)]
    private ?string $successMessage = null;

    #[ORM\Column(name: 'confirmation_email_subject', type: 'string', length: 250, nullable: true),
        Assert\Length(max: 250)]
    private ?string $confirmationEmailSubject = null;

    /**
     * @var array<string, string>|null labels keyed by the default translation group name
     */
    #[ORM\Column(name: 'group_labels', type: 'json', nullable: true)]
    private ?array $groupLabels = null;

    public function __construct(CustomForm $customForm, #[ORM\ManyToOne(targetEntity: Translation::class),
        ORM\JoinColumn(name: 'translation_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private TranslationInterface $translation)
    {
        $this->setCustomForm($customForm);
    }

    public function getCustomForm(): CustomForm
    {
        return $this->customForm;
    }

    /**
     * @return $this
     */
    public function setCustomForm(CustomForm $customForm): static
    {
        $this->customForm = $customForm;
        if (!$customForm->getTranslations()->contains($this)) {
            $customForm->getTranslations()->add($this);
        }

        return $this;
    }

    public function getTranslation(): TranslationInterface
    {
        return $this->translation;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    /**
     * @return $this
     */
    public function setDisplayName(?string $displayName): static
    {
        $this->displayName = $displayName;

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

    public function getEmail(): ?string
    {
        return $this->email;
    }

    /**
     * @return $this
     */
    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getSuccessMessage(): ?string
    {
        return $this->successMessage;
    }

    /**
     * @return $this
     */
    public function setSuccessMessage(?string $successMessage): static
    {
        $this->successMessage = $successMessage;

        return $this;
    }

    public function getConfirmationEmailSubject(): ?string
    {
        return $this->confirmationEmailSubject;
    }

    /**
     * @return $this
     */
    public function setConfirmationEmailSubject(?string $confirmationEmailSubject): static
    {
        $this->confirmationEmailSubject = $confirmationEmailSubject;

        return $this;
    }

    /**
     * @return array<string, string>|null
     */
    public function getGroupLabels(): ?array
    {
        return $this->groupLabels;
    }

    /**
     * @param array<string, string>|null $groupLabels
     *
     * @return $this
     */
    public function setGroupLabels(?array $groupLabels): static
    {
        $this->groupLabels = $groupLabels;

        return $this;
    }

    public function __clone()
    {
        $this->id = null;
    }
}
