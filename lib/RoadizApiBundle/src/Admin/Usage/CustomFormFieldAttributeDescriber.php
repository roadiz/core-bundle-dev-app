<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Repository\AdminReferenceRepository;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;

/**
 * `custom_form_answers` usage group of a document: custom form answers it is linked to
 * (CustomFormFieldAttribute), private or not (a public document is not an attachment for
 * DocumentVoter, but the answer still uses it), readable with CustomFormAnswerVoter::READ, as
 * `{id, customForm, label}` sorted by id.
 *
 * @internal
 */
final readonly class CustomFormFieldAttributeDescriber implements AdminReferrerDescriberInterface
{
    public function __construct(
        private AdminReferenceRepository $referenceRepository,
    ) {
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return CustomFormFieldAttribute::class;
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
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string
    {
        $qb->innerJoin($alias.'.customFormAnswer', $alias.'_answer');
        $item = $alias.'_answer.id';

        // ponytail: every answer is voted on, a document is linked to few answers.
        return $this->referenceRepository->restrictToGranted($qb, $item, CustomFormAnswer::class, CustomFormAnswerVoter::READ) ? $item : null;
    }

    #[\Override]
    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array
    {
        return array_map(
            fn (CustomFormAnswer $answer) => [
                'id' => $answer->getId(),
                'customForm' => $answer->getCustomForm()->getId(),
                'label' => $answer->getCustomForm()->getDisplayName(),
            ],
            $this->referenceRepository->findItems($qb, $item, CustomFormAnswer::class, $offset, $limit),
        );
    }
}
