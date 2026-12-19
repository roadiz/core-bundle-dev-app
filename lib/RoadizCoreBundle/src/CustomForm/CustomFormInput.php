<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Form\Constraint\HexadecimalColor;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Values of a custom form, as CustomFormManager::create() and update() set them. The technical name is derived from
 * the display name on creation only.
 */
final class CustomFormInput
{
    public function __construct(
        public string $displayName = '',
        public ?string $description = null,
        public ?string $email = null,
        public ?CustomFormRetentionTime $retentionTime = null,
        public bool $open = true,
        public ?\DateTime $closeDate = null,
        #[HexadecimalColor]
        public ?string $color = '#000000',
        public ?string $successMessage = null,
        #[Assert\Length(max: 250)]
        public ?string $confirmationEmailSubject = null,
    ) {
    }

    public static function fromCustomForm(CustomForm $customForm): self
    {
        return new self(
            $customForm->getDisplayName(),
            $customForm->getDescription(),
            $customForm->getEmail(),
            null !== $customForm->getRetentionTime() ? CustomFormRetentionTime::tryFrom($customForm->getRetentionTime()) : null,
            $customForm->isOpen(),
            $customForm->getCloseDate(),
            $customForm->getColor(),
            $customForm->getSuccessMessage(),
            $customForm->getConfirmationEmailSubject(),
        );
    }

    /**
     * Notification emails are separated by commas.
     */
    #[Assert\Callback]
    public function validateEmails(ExecutionContextInterface $context): void
    {
        self::validateEmailList($this->email, $context);
    }

    /**
     * @internal also validates translated notification emails
     */
    public static function validateEmailList(?string $emails, ExecutionContextInterface $context): void
    {
        foreach (array_filter(array_map(trim(...), explode(',', $emails ?? ''))) as $email) {
            if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $context->buildViolation('{{ value }} is not a valid email address.')
                    ->atPath('email')
                    ->setParameter('{{ value }}', $email)
                    ->setCode(Email::INVALID_FORMAT_ERROR)
                    ->addViolation();
            }
        }
    }
}
