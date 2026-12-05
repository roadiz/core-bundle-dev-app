<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `custom_form_answers` usage group of a document: custom form answers it is linked to, private
 * or not (a public document is not an attachment for DocumentVoter, but the answer still uses
 * it), readable with CustomFormAnswerVoter::READ, as `{id, customForm, label}` sorted by id.
 */
final readonly class DocumentCustomFormAnswersUsageContributor implements AdminUsageContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Document;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'custom_form_answers';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Custom form answers';
    }

    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        \assert($subject instanceof Document);

        // ponytail: loaded and voted in memory, a document is linked to few answers.
        $answers = [];
        foreach ($subject->getCustomFormFieldAttributes() as $attribute) {
            $answer = $attribute instanceof CustomFormFieldAttribute ? $attribute->getCustomFormAnswer() : null;
            if (null !== $answer && $this->authorizationChecker->isGranted(CustomFormAnswerVoter::READ, $answer)) {
                $answers[(int) $answer->getId()] = [
                    'id' => $answer->getId(),
                    'customForm' => $answer->getCustomForm()->getId(),
                    'label' => $answer->getCustomForm()->getDisplayName(),
                ];
            }
        }
        ksort($answers);

        return [\array_slice(array_values($answers), $offset, $limit), \count($answers)];
    }
}
