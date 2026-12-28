<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\Core\AbstractEntities\SequentialIdTrait;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use Symfony\Component\Serializer\Attribute as SymfonySerializer;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: CustomFormAnswerRepository::class),
    ORM\Table(name: 'custom_form_answers'),
    ORM\Index(columns: ['ip']),
    ORM\Index(columns: ['submitted_at']),
    ORM\Index(columns: ['custom_form_id', 'submitted_at'], name: 'answer_customform_submitted_at'),
    ORM\Index(columns: ['custom_form_id', 'locale'], name: 'answer_customform_locale')]
class CustomFormAnswer implements \Stringable, PersistableInterface
{
    use SequentialIdTrait;

    #[ORM\Column(name: 'ip', type: 'string', length: 46, nullable: false),
        SymfonySerializer\Groups(['custom_form_answer']),
        Assert\Length(max: 46)]
    private string $ip = '';

    #[ORM\Column(name: 'submitted_at', type: 'datetime', nullable: false),
        SymfonySerializer\Groups(['custom_form_answer'])]
    private \DateTime $submittedAt;

    /**
     * Locale of the translation the answer was submitted in, null for older answers or answers created by code.
     * A string, not a relation: deleting a translation keeps its answers.
     */
    #[ORM\Column(name: 'locale', type: 'string', length: 10, nullable: true),
        SymfonySerializer\Groups(['custom_form_answer']),
        Assert\Length(max: 10)]
    private ?string $locale = null;

    /**
     * When the answer was marked as processed (handled by the team), null while it is not.
     */
    #[ORM\Column(name: 'processed_at', type: 'datetime', nullable: true),
        SymfonySerializer\Groups(['custom_form_answer'])]
    private ?\DateTime $processedAt = null;

    /**
     * User identifier of the local account that marked the answer as processed ("system" for the console, null for
     * a user without local account, such as an OpenID account), as logs store it.
     * A string, not a relation: deleting the user keeps the processing. Personal data kept only while the account
     * exists: renaming the user updates it, deleting the user sets it to null (CustomFormAnswerProcessedBySubscriber).
     */
    #[ORM\Column(name: 'processed_by', type: 'string', length: 255, nullable: true),
        SymfonySerializer\Groups(['custom_form_answer']),
        Assert\Length(max: 255)]
    private ?string $processedBy = null;

    /**
     * @var Collection<int, CustomFormFieldAttribute>
     */
    #[ORM\OneToMany(
        mappedBy: 'customFormAnswer',
        targetEntity: CustomFormFieldAttribute::class,
        cascade: ['ALL'],
        orphanRemoval: true
    ),
        SymfonySerializer\Groups(['custom_form_answer'])]
    private Collection $answerFields;

    #[ORM\ManyToOne(
        targetEntity: CustomForm::class,
        inversedBy: 'customFormAnswers'
    ),
        ORM\JoinColumn(name: 'custom_form_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE'),
        SymfonySerializer\Ignore]
    private CustomForm $customForm;

    public function __construct()
    {
        $this->answerFields = new ArrayCollection();
        $this->submittedAt = new \DateTime();
    }

    /**
     * @return $this
     */
    public function addAnswerField(CustomFormFieldAttribute $field): static
    {
        if (!$this->getAnswerFields()->contains($field)) {
            $this->getAnswerFields()->add($field);
        }

        return $this;
    }

    /**
     * @return Collection<int, CustomFormFieldAttribute>
     */
    public function getAnswerFields(): Collection
    {
        return $this->answerFields;
    }

    /**
     * @return $this
     */
    public function removeAnswerField(CustomFormFieldAttribute $field): static
    {
        if ($this->getAnswerFields()->contains($field)) {
            $this->getAnswerFields()->removeElement($field);
        }

        return $this;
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

        return $this;
    }

    #[\Override]
    public function __toString(): string
    {
        return (string) $this->getId();
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    /**
     * @return $this
     */
    public function setIp(string $ip): static
    {
        $this->ip = $ip;

        return $this;
    }

    public function getSubmittedAt(): ?\DateTime
    {
        return $this->submittedAt;
    }

    /**
     * @return $this
     */
    public function setSubmittedAt(\DateTime $submittedAt): static
    {
        $this->submittedAt = $submittedAt;

        return $this;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * @return $this
     */
    public function setLocale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    public function getProcessedAt(): ?\DateTime
    {
        return $this->processedAt;
    }

    public function getProcessedBy(): ?string
    {
        return $this->processedBy;
    }

    public function isProcessed(): bool
    {
        return null !== $this->processedAt;
    }

    public function getEmail(): ?string
    {
        $attribute = $this->getAnswerFields()
            ->filter(fn (CustomFormFieldAttribute $attribute) => $attribute->getCustomFormField()->isEmail())
            ->first();

        if (!$attribute instanceof CustomFormFieldAttribute) {
            return null;
        }

        $email = $attribute->getValue();

        if (null === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $email;
    }

    /**
     * @param bool $namesAsKeys Use fields name as key. Default: true
     *
     * @throws \Exception
     */
    public function toArray(bool $namesAsKeys = true): array
    {
        $answers = [];
        /** @var CustomFormFieldAttribute $answer */
        foreach ($this->answerFields as $answer) {
            $field = $answer->getCustomFormField();
            if ($namesAsKeys) {
                $answers[$field->getName()] = $answer->getValue();
            } else {
                $answers[] = [
                    'name' => $field->getName(),
                    'label' => $field->getLabel(),
                    'description' => $field->getDescription(),
                    'value' => $answer->getValue(),
                ];
            }
        }

        return $answers;
    }
}
