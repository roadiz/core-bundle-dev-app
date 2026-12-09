<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Entity;

use ApiPlatform\Metadata\ApiFilter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\Core\AbstractEntities\DateTimedInterface;
use RZ\Roadiz\Core\AbstractEntities\DateTimedTrait;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\Core\AbstractEntities\SequentialIdTrait;
use RZ\Roadiz\CoreBundle\Api\Filter as RoadizFilter;
use RZ\Roadiz\CoreBundle\Repository\CustomFormRepository;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute as SymfonySerializer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * CustomForms describe each node structure family,
 * They are mandatory before creating any Node.
 */
#[ORM\Entity(repositoryClass: CustomFormRepository::class),
    ORM\Table(name: 'custom_forms'),
    ORM\HasLifecycleCallbacks,
    UniqueEntity(fields: ['name']),
    ORM\Index(columns: ['created_at'], name: 'custom_form_created_at'),
    ORM\Index(columns: ['updated_at'], name: 'custom_form_updated_at'),
    ORM\Index(columns: ['webhook_enabled'], name: 'custom_form_webhook_enabled'),
    ORM\Index(columns: ['webhook_provider'], name: 'custom_form_webhook_provider'),]
class CustomForm implements DateTimedInterface, PersistableInterface
{
    use SequentialIdTrait;
    use DateTimedTrait;

    #[ORM\Column(name: 'color', type: 'string', length: 7, unique: false, nullable: true),
        Assert\Length(max: 7),
        SymfonySerializer\Groups(['custom_form', 'nodes_sources']),]
    protected ?string $color = '#000000';

    #[ORM\Column(type: 'string', length: 250, unique: true),
        SymfonySerializer\Groups(['custom_form', 'nodes_sources']),
        Assert\NotNull(),
        Assert\NotBlank(),
        Assert\Length(max: 250),]
    private string $name = 'Untitled';

    #[ORM\Column(name: 'display_name', type: 'string', length: 250),
        SymfonySerializer\Groups(['custom_form', 'nodes_sources']),
        Assert\NotNull(),
        Assert\NotBlank(),
        Assert\Length(max: 250),]
    private string $displayName = 'Untitled';

    #[ORM\Column(type: 'text', nullable: true),
        SymfonySerializer\Groups(['custom_form', 'nodes_sources']),]
    private ?string $description = null;

    #[ORM\Column(type: 'text', nullable: true),
        SymfonySerializer\Groups(['custom_form:export']),
        Assert\NotBlank(),]
    private ?string $email = null;

    #[ORM\Column(type: 'string', length: 15, nullable: true),
        SymfonySerializer\Groups(['custom_form:export']),
        Assert\Length(max: 15),]
    private ?string $retentionTime = null;

    #[ORM\Column(type: 'boolean', nullable: false, options: ['default' => true]),
        SymfonySerializer\Ignore()]
    private bool $open = true;

    #[ApiFilter(RoadizFilter\ArchiveFilter::class),
        ORM\Column(name: 'close_date', type: 'datetime', nullable: true),
        SymfonySerializer\Ignore()]
    private ?\DateTime $closeDate = null;

    #[ORM\Column(name: 'webhook_enabled', type: 'boolean', nullable: false, options: ['default' => false]),
        SymfonySerializer\Groups(['custom_form:export'])]
    private bool $webhookEnabled = false;

    #[ORM\Column(name: 'webhook_provider', type: 'string', length: 50, nullable: true),
        SymfonySerializer\Groups(['custom_form:export']),
        Assert\Length(max: 50)]
    private ?string $webhookProvider = null;

    #[ORM\Column(name: 'webhook_field_mapping', type: 'json', nullable: true),
        SymfonySerializer\Groups(['custom_form:export'])]
    private ?array $webhookFieldMapping = null;

    #[ORM\Column(name: 'webhook_extra_config', type: 'json', nullable: true),
        SymfonySerializer\Groups(['custom_form:export'])]
    private ?array $webhookExtraConfig = null;

    /**
     * @var Collection<int, CustomFormField>
     */
    #[ORM\OneToMany(
        mappedBy: 'customForm',
        targetEntity: CustomFormField::class,
        cascade: ['ALL'],
        orphanRemoval: true
    ),
        ORM\OrderBy(['position' => 'ASC']),
        SymfonySerializer\Ignore()]
    private Collection $fields;

    /**
     * @var Collection<int, CustomFormAnswer>
     */
    #[ORM\OneToMany(
        mappedBy: 'customForm',
        targetEntity: CustomFormAnswer::class,
        cascade: ['ALL'],
        orphanRemoval: true
    ),
        SymfonySerializer\Ignore]
    private Collection $customFormAnswers;

    /**
     * @var Collection<int, NodesCustomForms>
     */
    #[ORM\OneToMany(mappedBy: 'customForm', targetEntity: NodesCustomForms::class, fetch: 'EXTRA_LAZY'),
        SymfonySerializer\Ignore]
    private Collection $nodes;

    public function __construct()
    {
        $this->fields = new ArrayCollection();
        $this->customFormAnswers = new ArrayCollection();
        $this->nodes = new ArrayCollection();
        $this->initDateTimedTrait();
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    /**
     * The technical name follows the display name only until the custom form is saved: then it is fixed, as
     * answers, exports and integrations refer to it. Rename it explicitly with setName().
     *
     * @return $this
     */
    public function setDisplayName(?string $displayName): static
    {
        $this->displayName = $displayName ?? '';
        if (null === $this->id) {
            $this->setName($displayName ?? '');
        }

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

    /**
     * @return $this
     */
    public function setOpen(bool $open): static
    {
        $this->open = $open;

        return $this;
    }

    public function getCloseDate(): ?\DateTime
    {
        return $this->closeDate;
    }

    /**
     * @return $this
     */
    public function setCloseDate(?\DateTime $closeDate): static
    {
        $this->closeDate = $closeDate;

        return $this;
    }

    /**
     * Combine open flag and closeDate to determine
     * if current form is still available.
     */
    #[SymfonySerializer\Groups(['custom_form', 'nodes_sources'])]
    #[SymfonySerializer\SerializedName('open')]
    public function isFormStillOpen(): bool
    {
        return (null === $this->getCloseDate() || $this->getCloseDate() >= (new \DateTime('now')))
            && true === $this->open;
    }

    /**
     * Gets the value of color.
     */
    public function getColor(): ?string
    {
        return $this->color;
    }

    /**
     * Sets the value of color.
     *
     * @return $this
     */
    public function setColor(?string $color): static
    {
        $this->color = $color;

        return $this;
    }

    /**
     * Get every node-type fields names in
     * a simple array.
     */
    public function getFieldsNames(): array
    {
        $namesArray = [];

        foreach ($this->getFields() as $field) {
            $namesArray[] = $field->getName();
        }

        return $namesArray;
    }

    public function getFields(): Collection
    {
        return $this->fields;
    }

    /**
     * Get every node-type fields names in
     * a simple array.
     */
    public function getFieldsLabels(): array
    {
        $namesArray = [];

        foreach ($this->getFields() as $field) {
            $namesArray[] = $field->getLabel();
        }

        return $namesArray;
    }

    public function addField(CustomFormField $field): CustomForm
    {
        if (!$this->getFields()->contains($field)) {
            $this->getFields()->add($field);
            $field->setCustomForm($this);
        }

        return $this;
    }

    public function removeField(CustomFormField $field): CustomForm
    {
        if ($this->getFields()->contains($field)) {
            $this->getFields()->removeElement($field);
        }

        return $this;
    }

    /**
     * @return Collection<int, CustomFormAnswer>
     */
    public function getCustomFormAnswers(): Collection
    {
        return $this->customFormAnswers;
    }

    public function getOneLineSummary(): string
    {
        return $this->getId().' — '.$this->getName().
            ' — Open : '.($this->isOpen() ? 'true' : 'false').PHP_EOL;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return $this
     */
    public function setName(string $name): static
    {
        $this->name = StringHandler::slugify($name);

        return $this;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function getRetentionTime(): ?string
    {
        return $this->retentionTime;
    }

    public function getRetentionTimeInterval(): ?\DateInterval
    {
        try {
            return null !== $this->getRetentionTime() ? new \DateInterval($this->getRetentionTime()) : null;
        } catch (\Exception) {
            return null;
        }
    }

    public function setRetentionTime(?string $retentionTime): CustomForm
    {
        $this->retentionTime = $retentionTime;

        return $this;
    }

    public function isWebhookEnabled(): bool
    {
        return $this->webhookEnabled;
    }

    public function setWebhookEnabled(bool $webhookEnabled): CustomForm
    {
        $this->webhookEnabled = $webhookEnabled;

        return $this;
    }

    public function getWebhookProvider(): ?string
    {
        return $this->webhookProvider;
    }

    public function setWebhookProvider(?string $webhookProvider): CustomForm
    {
        $this->webhookProvider = $webhookProvider;

        return $this;
    }

    public function getWebhookFieldMapping(): ?array
    {
        return $this->webhookFieldMapping;
    }

    public function setWebhookFieldMapping(?array $webhookFieldMapping): CustomForm
    {
        $this->webhookFieldMapping = $webhookFieldMapping;

        return $this;
    }

    public function getWebhookExtraConfig(): ?array
    {
        return $this->webhookExtraConfig;
    }

    public function setWebhookExtraConfig(?array $webhookExtraConfig): CustomForm
    {
        $this->webhookExtraConfig = $webhookExtraConfig;

        return $this;
    }

    /**
     * @return string $text
     */
    public function getFieldsSummary(): string
    {
        $text = '|'.PHP_EOL;
        foreach ($this->getFields() as $field) {
            $text .= '|--- '.$field->getOneLineSummary();
        }

        return $text;
    }

    public function getNodes(): Collection
    {
        return $this->nodes;
    }

    public function __clone()
    {
        if ($this->id) {
            $this->id = null;
            $suffix = '-'.uniqid();
            // Both columns hold 250 characters.
            $this->name = mb_substr($this->name, 0, 250 - mb_strlen($suffix)).$suffix;
            $this->displayName = mb_substr($this->displayName, 0, 250 - mb_strlen($suffix)).$suffix;
            $this->customFormAnswers = new ArrayCollection();
            $fields = $this->getFields();
            $this->fields = new ArrayCollection();
            /** @var CustomFormField $field */
            foreach ($fields as $field) {
                $cloneField = clone $field;
                $this->fields->add($cloneField);
                $cloneField->setCustomForm($this);
            }
            $this->nodes = new ArrayCollection();
            $this->setCreatedAt(new \DateTime());
            $this->setUpdatedAt(new \DateTime());
        }
    }
}
