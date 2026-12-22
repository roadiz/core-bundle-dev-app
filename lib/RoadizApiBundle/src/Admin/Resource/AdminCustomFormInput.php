<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormRetentionTime;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/custom_forms` (CustomFormManager::create), validated by the service as the back-office form.
 *
 * @internal
 */
final class AdminCustomFormInput
{
    public function __construct(
        /** Display name; the technical name is derived from it (unique slug), then fixed. */
        public string $displayName = '',
        public ?string $description = null,
        /** Notification emails, separated by commas. */
        public ?string $email = null,
        public ?string $successMessage = null,
        public ?string $confirmationEmailSubject = null,
        /** How long answers are kept (P7D, P14D, P1M, P3M, P6M, P1Y, P2Y), null for ever. */
        #[Assert\Choice(callback: [self::class, 'retentionTimes'])]
        public ?string $retentionTime = null,
        public bool $open = true,
        public ?\DateTime $closeDate = null,
        /** Hexadecimal color (`#rrggbb`), null for none. */
        public ?string $color = '#000000',
    ) {
    }

    /**
     * @return list<string>
     */
    public static function retentionTimes(): array
    {
        return array_map(fn (CustomFormRetentionTime $case) => $case->value, CustomFormRetentionTime::cases());
    }

    public function toCoreInput(): CustomFormInput
    {
        return new CustomFormInput(
            $this->displayName,
            $this->description,
            $this->email,
            null !== $this->retentionTime ? CustomFormRetentionTime::tryFrom($this->retentionTime) : null,
            $this->open,
            $this->closeDate,
            $this->color,
            $this->successMessage,
            $this->confirmationEmailSubject,
        );
    }

    /**
     * The custom form to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): CustomForm
    {
        return (new CustomForm())->setDisplayName($this->displayName);
    }
}
